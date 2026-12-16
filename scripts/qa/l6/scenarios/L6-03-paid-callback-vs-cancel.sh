#!/usr/bin/env bash
# L6-03: staff cancel an unpaid VA order while the customer pays it.
#  a) the customer pays before staff's reconcile reads the payment: the
#     cancel must settle the order instead of cancelling it;
#  b) the customer pays after staff's reconcile read it unpaid and before
#     that status answer reaches the app: the Payment API has no cancel, so
#     the order is cancelled locally and the late capture becomes a
#     paid_after_cancellation dispute.
scenario=L6-03
. "$(dirname "$0")/../env.sh"
. "$(dirname "$0")/lib.sh"

order_for() {
    local email="l6-03$1-$run_id@example.com" product token
    probe customer "$email" >/dev/null
    product=$(probe product "L6-03$1-$run_id" 3)
    token=$(probe login "$email")
    probe checkout "$token" "$product" 1 3 | sed -E 's/.*"order":"([^"]+)".*/\1/'
}

order=$(order_for a)
charge=$(probe payment-id "$order")
step "a) setup: order $order, BCA VA charge $charge; the customer pays: $(pay "$charge")"
gate status "$charge"
bg webhook probe webhook "$charge"
arrived status "$charge"
step "a) the paid callback is reading the payment back (held); staff press cancel"
bg staff probe staff-cancel "$order"
arrived status "$charge" 2
release status "$charge"
join staff
join webhook
state=$(probe state "$order")
printf '    a) %s\n' "$state" | tee -a "$evidence"
python3 -c 'import json,sys; s=json.load(sys.stdin); sys.exit(not (s["payment_status"]=="paid" and s["status"]=="processing" and not s["stock_released_at"] and len([t for t in s["transactions"] if t["type"]=="capture" and t["status"]=="success"])==1))' <<<"$state"

order=$(order_for b)
charge=$(probe payment-id "$order")
step "b) setup: order $order, BCA VA charge $charge"
gate status-answer "$charge"
bg staff probe staff-cancel "$order"
arrived status-answer "$charge"
step "b) staff cancel's GET status read the payment unpaid (its answer is held); the customer pays now: $(pay "$charge")"
release status-answer "$charge"
join staff
step "b) Komerce calls back for the paid VA"
probe webhook "$charge" | sed 's/^/    webhook: /' | tee -a "$evidence"
state=$(probe state "$order")
printf '    b) %s\n' "$state" | tee -a "$evidence"
python3 -c 'import json,sys; s=json.load(sys.stdin); sys.exit(not (s["payment_status"]=="voided" and s["status"]=="cancelled" and len([d for d in s["disputes"] if d["type"]=="paid_after_cancellation"])==1 and sum(m["quantity"] for m in s["stock_movements"])==0))' <<<"$state"
