#!/usr/bin/env bash
# L6-09: replay of the TLA+ counterexample for EveryCaptureAccounted with
# Provider = "qrisly" (15 steps). QRISLY has no cancel endpoint, so after
# "pay again" the old QR stays payable; the customer pays both. The capture
# that reaches MarkOrderPaid second is answered 200 and recorded nowhere.
# Trace steps that only read (StaffStarts) are moved next to the step they
# commute with; the comment of each step names the trace action.
scenario=L6-09
. "$(dirname "$0")/../env.sh"
. "$(dirname "$0")/lib.sh"

email="l6-09-$run_id@example.com"
probe customer "$email" >/dev/null
product=$(probe product "L6-09-$run_id" 3)
token=$(probe login "$email")
placed=$(probe checkout "$token" "$product" 1 13)
order=$(echo "$placed" | sed -E 's/.*"order":"([^"]+)".*/\1/')
charge1=$(probe payment-id "$order")
step "setup: order $order placed through the API with QRIS (QRISLY), QR history $charge1 (fake Komerce)"
mark=$(fake_calls_mark)

gate qr-create any
bg retry probe retry "$token" "$order"
arrived qr-create any
step "3-4, 7 RetryStarts, RetryRetrievesPrev, RetryMarksFailed: \"pay again\" reconciled QR $charge1 (unpaid), marked it failed, and is creating a new QR (held)"
step "5 CustomerPays(1): the customer pays the old QR $charge1: $(pay "$charge1")"
touch "$(sqlgate staff)"
bg staff probe staff-cancel "$order" --pause-before-sql="$order_lock_sql" --gate="$(sqlgate staff)"
if [ "$(sql_arrived_or_done staff)" = held ]; then
    step "2, 6 StaffStarts, CancelReconciles: staff cancel read the order, Komerce says QR $charge1 is paid; its MarkOrderPaid is about to lock the order (held)"
else
    step "2, 6 StaffStarts: staff cancel finished without reaching the order lock"
fi
release qr-create any
join retry
charge2=$(probe payment-id "$order")
step "8-9 RetryCreatesCharge, RetryPersists: the retry saved QR $charge2 and showed it to the customer"
step "10 CustomerPays(2): the customer pays the new QR $charge2 too: $(pay "$charge2")"
gate qr-status "$charge2"
bg webhook probe qr-webhook "$charge2"
arrived qr-status "$charge2"
step "11-13 WebhookArrives, WebhookRead, WebhookRetrieve: QRISLY calls back for $charge2; the order reads unpaid; its status read-back is in flight (held)"
sql_release staff
join staff
if grep -q error "$L6_RUN/$scenario.staff.out"; then
    step "14 CancelReconcileLock: not reached, the staff cancel was refused while \"pay again\" held the order's payment lock"
else
    step "14 CancelReconcileLock: staff cancel's reconcile captured QR $charge1 and marked the order paid (the cancel stops there)"
fi
release qr-status "$charge2"
join webhook
step "15 WebhookLock: the callback for $charge2 reached MarkOrderPaid after the order was paid"

step "afterwards Komerce delivers the callback of each paid QR (again):"
probe qr-webhook "$charge1" | sed 's/^/    webhook '"$charge1"': /' | tee -a "$evidence"
probe qr-webhook "$charge2" | sed 's/^/    webhook '"$charge2"': /' | tee -a "$evidence"
step "fake Komerce calls during the replay:"
fake_calls_since "$mark" | sed 's/^/    /' | tee -a "$evidence"
step "final state (charge $charge2 is paid at Komerce):"
probe state "$order" | tee -a "$evidence"
