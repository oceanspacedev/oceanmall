#!/usr/bin/env bash
# L6-03: staff cancel an unpaid VA order while the customer pays it.
#  a) the customer pays before staff's reconcile reads the payment: the
#     cancel must settle the order instead of cancelling it;
#  b) the customer pays after staff's reconcile read it unpaid and before
#     staff's cancel call reaches Komerce: Komerce refuses the cancel.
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
probe staff-cancel "$order" | sed 's/^/    staff: /' | tee -a "$evidence"
release status "$charge"
join webhook
probe state "$order" | sed 's/^/    a) /' | tee -a "$evidence"

order=$(order_for b)
charge=$(probe payment-id "$order")
step "b) setup: order $order, BCA VA charge $charge"
gate cancel "$charge"
bg staff probe staff-cancel "$order"
arrived cancel "$charge"
step "b) staff cancel read the payment (unpaid) and is calling Komerce cancel (held); the customer pays now: $(pay "$charge")"
release cancel "$charge"
join staff
step "b) Komerce calls back for the paid VA"
probe webhook "$charge" | sed 's/^/    webhook: /' | tee -a "$evidence"
probe state "$order" | sed 's/^/    b) /' | tee -a "$evidence"
