#!/usr/bin/env bash
# L6-10: replay of the TLA+ counterexample for NoChargeForClosedOrder with
# Provider = "qrisly" and staff refunds in the model (10 steps): "pay again"
# reads the old QR unpaid; the customer pays it, the callback settles the
# order and staff refund it in full; the retry then re-checks only "paid".
scenario=L6-10
. "$(dirname "$0")/../env.sh"
. "$(dirname "$0")/lib.sh"

email="l6-10-$run_id@example.com"
probe customer "$email" >/dev/null
product=$(probe product "L6-10-$run_id" 3)
token=$(probe login "$email")
order=$(probe checkout "$token" "$product" 1 13 | sed -E 's/.*"order":"([^"]+)".*/\1/')
charge1=$(probe payment-id "$order")
step "setup: order $order placed through the API with QRIS (QRISLY), QR $charge1"
mark=$(fake_calls_mark)
touch "$(sqlgate retry)"
bg retry probe retry-direct "$order" --pause-before-sql='/^update "sh_payment_transactions" set "status"/' --gate="$(sqlgate retry)"
if [ "$(sql_arrived_or_done retry)" = held ]; then
    step "1-2 RetryStarts, RetryRetrievesPrev: \"pay again\" (RetryOrderPayment, as the API runs it) read QR $charge1 unpaid and is about to mark it failed (held)"
else
    step "1-2: the retry finished before marking the old QR failed"
fi
step "3 CustomerPays(1): the customer pays the old QR: $(pay "$charge1")"
step "4-7 Webhook: QRISLY calls back for $charge1"
probe qr-webhook "$charge1" | sed 's/^/    webhook: /' | tee -a "$evidence"
step "8 StaffRefunds: staff record a full refund (RecordOrderRefund, as the cpanel refund form)"
probe refund "$order" 115000 | sed 's/^/    refund: /' | tee -a "$evidence"
sql_release retry
join retry
step "9-10 RetryMarksFailed, RetryCreatesCharge: the retry continues after the refund"
step "fake Komerce calls during the replay:"
fake_calls_since "$mark" | sed 's/^/    /' | tee -a "$evidence"
step "final state:"
probe state "$order" | tee -a "$evidence"
