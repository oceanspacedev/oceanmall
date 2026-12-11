#!/usr/bin/env bash
# L6-08: replay of the TLA+ counterexample for NoChargeForClosedOrder /
# VoidedOrderHasNoPayableCharge with Cancellers = {"expiry"} (11 steps):
# the VA expires, orders:expire-unpaid starts cancelling the order, and the
# customer presses "pay again" before the expiry's cancel transaction commits.
scenario=L6-08
. "$(dirname "$0")/../env.sh"
. "$(dirname "$0")/lib.sh"

email="l6-08-$run_id@example.com"
probe customer "$email" >/dev/null
product=$(probe product "L6-08-$run_id" 3)
token=$(probe login "$email")
placed=$(probe checkout "$token" "$product" 1 3)
order=$(echo "$placed" | sed -E 's/.*"order":"([^"]+)".*/\1/')
charge1=$(probe payment-id "$order")
step "setup: order $order placed through the API with BCA VA, charge $charge1 (fake Komerce)"
mark=$(fake_calls_mark)

step "1 ChargeExpires: the VA passes its expiry ($(expire_charge "$charge1")); $(probe expire-now "$order")"
gate cancel "$charge1"
bg expiry php artisan orders:expire-unpaid
step "2-4 ExpiryStarts, CancelReconciles, CancelRemote: orders:expire-unpaid reads the list, asks Komerce (EXPIRED) and calls cancel for $charge1 (held)"
arrived cancel "$charge1"
sleep 3.2   # PaymentClient caches a status answer for 3 s; the retry below asks Komerce itself
gate status "$charge1"
bg retry probe retry "$token" "$order"
if [ "$(arrived_or_done status "$charge1" retry)" = held ]; then
    step "5-6 RetryStarts: the customer's POST /orders/$order/retry-payment passed canRetry (order still new/pending) and is reading charge $charge1 (held)"
else
    step "5-6 RetryStarts: the customer's POST /orders/$order/retry-payment finished before reaching Komerce"
fi
release cancel "$charge1"
step "7 CancelRefresh, CancelLocal: the expiry's cancel call answers, the order is refreshed and cancelled under the row lock"
join expiry
release status "$charge1"
join retry
if grep -q '"http":200' "$L6_RUN/$scenario.retry.out"; then
    step "8-11 RetryRetrievesPrev, RetryMarksFailed, RetryCreatesCharge, RetryPersists: the retry went on and opened a new charge"
else
    step "8-11: not reached, the retry was refused"
fi

charge2=$(probe payment-id "$order")
if [ "$charge2" != "$charge1" ]; then
    step "consequence: the customer pays the VA the retry showed them ($charge2: $(pay "$charge2")) and Komerce calls back"
    probe webhook "$charge2" | sed 's/^/    webhook: /' | tee -a "$evidence"
fi
step "fake Komerce calls during the replay:"
fake_calls_since "$mark" | sed 's/^/    /' | tee -a "$evidence"
step "final state:"
probe state "$order" | tee -a "$evidence"
