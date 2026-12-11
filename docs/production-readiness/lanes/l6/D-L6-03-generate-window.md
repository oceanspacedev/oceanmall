# D-L6-03 follow-up: settlement during QR generation

Grok 4.7 reviewed `8b0da3d` and found that pay again could still save a new
QR on an order paid or refunded while Komerce generated that QR. This is the
persisted half of D-L6-04 (`evidence/L6-11.txt`).

## Root cause

`RetryKomercePayment` rechecks the order before `CreateKomercePayment` calls
the provider, then `CreateKomercePayment` saved the returned charge without
reading the order again. `MarkOrderPaid` and `RecordOrderRefund` take the order
row lock, not `OrderPaymentLock`, so both can commit during the generate call.
The first wrong step is the write: it made the new charge `payment_ref` of an
order whose state it never checked at write time.

## Fix

`5a3f206`, `app/Integrations/Komerce/Actions/Payment/CreateKomercePayment.php:42-58`.
After the provider call, `handle()` locks the order row, refuses with
`PaymentRetryRefused` when `MarkOrderPaid::holdsCapture()` or
`MarkOrderPaid::isClosed()` is true, and saves the charge in the same
transaction. `RetryKomercePayment` already rethrows that exception, so the
customer gets the existing refusal. A settlement or refund either commits
before the check, and the retry is refused, or waits on the row lock until
the save commits. No lock or transaction spans the HTTP call. First-checkout
persistence (`persistResult()` from `KomerceDriver::afterPaymentInitiated()`)
is unchanged.

Making mark-paid and refund take `OrderPaymentLock` was not chosen. It is a
120 s cache lease held across the provider call, so a paid callback would wait
or need a 503 for redelivery. It also cannot stop the customer from paying
the old QR. The row lock both writers already take is enough to make the
check and the write atomic.

## The refused charge

QR 9002 exists at the provider but is never saved, never returned and never
shown, so the customer has nothing to pay. QRISLY has no cancel endpoint (the
sandbox QRIS cancel answers 404), so it is left to expire at its
`expiry_time`. A refused Payment API charge is likewise never shown and left
to expire (inferred, not observed). The code does not cancel the refused
charge or keep its reference: a callback for it finds no transaction or
order (`MarkOrderPaidFromKomerce` answers `no_transaction`; code reading).

## Still open

- The old QR can still be paid after the new QR is saved, because QRISLY
  cannot revoke it. The order then becomes paid with the new QR as its
  `payment_ref`. Paying that QR too goes to the D-L6-02 double-payment
  dispute path (code reading, not replayed).
  This is the D-L6-04 owner decision in `questions.md`, unchanged.
- The model rule NoChargeForClosedOrder also counts a charge *opened* for a
  closed order (`RetryCreatesCharge`). No lock prevents that remote call, so
  the strict check should still report it (model reading; the check was not
  rerun). The model, anchors and sync commit (`13546dc`) were not changed.
- The L6-11 replay was not rerun. It writes a new order into
  `oceanmall_l6_probe` and would change the L6-14 counts.

## Evidence

`evidence/D-L6-03-generate-window.txt`. Tests:
`RetryAfterRefundTest::test_pay_again_keeps_no_qr_generated_while_the_order_was_settled`
(paid; paid then partially refunded; paid then fully refunded).

- At `1994262` (tests, no fix) all three fail on SQLite and PostgreSQL with
  `payment_ref` `'9002'` where `'9001'` is expected, and the order paid,
  partially refunded or refunded as set.
- At `5a3f206`, SQLite full suite: 1499 tests, 1499 passed.
- At `5a3f206`, PostgreSQL full suite: 1499 tests, 1481 passed, 4 failed,
  13 errors, 1 skipped. Those 17 fail identically with the fix removed, so
  this change does not cause them. Most are PostgreSQL test portability
  issues (see the evidence). The focused payment set (85 tests) passes on
  PostgreSQL.
