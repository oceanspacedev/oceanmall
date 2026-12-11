#!/usr/bin/env bash
# L6-11: the open finding D-L6-04 (the strict-timing variant of the
# NoChargeForClosedOrder counterexample with Provider = "qrisly"). "Pay again"
# has passed its last re-check and is inside its QRISLY create call when the
# old QR is paid, settled and fully refunded.
scenario=L6-11
. "$(dirname "$0")/../env.sh"
. "$(dirname "$0")/lib.sh"

email="l6-11-$run_id@example.com"
probe customer "$email" >/dev/null
product=$(probe product "L6-11-$run_id" 3)
token=$(probe login "$email")
order=$(probe checkout "$token" "$product" 1 13 | sed -E 's/.*"order":"([^"]+)".*/\1/')
charge1=$(probe payment-id "$order")
step "setup: order $order placed through the API with QRIS (QRISLY), QR $charge1"
mark=$(fake_calls_mark)
gate qr-create any
bg retry probe retry-direct "$order"
arrived qr-create any
step "RetryMarksFailed, RetryCreatesCharge: \"pay again\" re-checked the order (open, unpaid) and is inside its QRISLY create call (held)"
step "CustomerPays(1): the customer pays the old QR: $(pay "$charge1")"
probe qr-webhook "$charge1" | sed 's/^/    webhook: /' | tee -a "$evidence"
step "StaffRefunds: staff record a full refund"
probe refund "$order" 115000 | sed 's/^/    refund: /' | tee -a "$evidence"
release qr-create any
join retry
step "RetryPersists: the retry saved the new QR"
step "fake Komerce calls during the replay:"
fake_calls_since "$mark" | sed 's/^/    /' | tee -a "$evidence"
step "final state:"
probe state "$order" | tee -a "$evidence"
