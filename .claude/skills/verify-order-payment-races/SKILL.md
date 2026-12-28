---
name: verify-order-payment-races
description: "Model-check OceanMall's order money state under concurrent processes (Komerce paid callbacks, manual-transfer proof approvals, orders:expire-unpaid, staff and customer cancel, staff refunds, pay again, coupon and stock release, fulfilment) with TLA+/TLC. Use before merging any change to MarkOrderPaid, MarkOrderPaidFromKomerce, VerifyPaymentProof, RecordOrderRefund, CancelOrderWithProviders, CancelUnpaidKomerceOrder, ExpireUnpaidOrders, RetryOrderPayment, RetryKomercePayment, OrderPaymentLock, ReleaseDiscountOnOrderCancelled, ReleaseOrderShipmentStock, ShipmentFulfillment or KomerceDeliveryFulfillment, or when a payment, refund or stock bug looks like a race."
---

# Verify order payment races

Tests run one process at a time. Money goes wrong here when two processes touch one order at
once: a Komerce paid callback, a staff approval of a manual-transfer proof, the 15-minute
`orders:expire-unpaid` job, a staff or customer cancel, a staff refund, the customer's "pay
again", and the listeners and fulfilment that follow. This skill checks every order of their
steps in a small model of one order, for the Komerce Payment API, QRISLY and manual transfer,
against seventeen rules the code promises.

## The rules

Harm if broken is in brackets.

| Rule | Plain sentence | Code that promises it |
|---|---|---|
| OrderPaidFiresOnce | OrderPaid fires once per order. [double fulfilment, invoice, paid mail] | `app/Actions/Orders/MarkOrderPaid.php:28` |
| CancelledOrderNeverPaid | A cancelled or voided order is never marked paid. [a cancelled order revived and shipped] | `MarkOrderPaid.php:65`, `MarkOrderPaidFromKomerce.php:133` |
| RefundedOrderNeverRepaid | A partially or fully refunded order is never marked paid again. [refund erased, OrderPaid twice] | `MarkOrderPaid.php:69`, `:133`, `:137` |
| ExpiryNeverCancelsPaid | The expiry never cancels an order that was paid meanwhile. [paid order cancelled, stock resold] | `CancelOrderWithProviders.php:173` |
| ExpiryOnlyWhileAwaitingPayment | Only New + Pending can be cancelled by expiry at its final locked write, including after provider reconciliation. [refunded order cancelled, reservation released] | `ExpireUnpaidOrders`, `KomerceDriver`, `CancelUnpaidKomerceOrder`, `CancelOrderWithProviders::expireLocally` |
| EveryCaptureAccounted | Every paid charge Komerce got a 200 for is the order's capture or a payment dispute. [money on no record, never refunded] | `MarkOrderPaidFromKomerce.php:75`, `:140`, `:205` |
| NoChargeForClosedOrder | No replacement charge is opened or persisted for a cancelled, voided or fully refunded order. [an extra payable charge] | `RetryKomercePayment.php:65`, `CreateKomercePayment.php:46-55` |
| OnePayableCharge | The customer never holds two charges of one order that can both be paid. [paid twice] | `RetryKomercePayment.php` `closePreviousCharges` |
| StockReleasedOnce | Reserved stock goes back at most once. [phantom stock, oversell] | `ReleaseOrderShipmentStock.php:19` |
| CancelledGoodsNeverShip | Once a cancel has played out, the courier never collects a cancelled order. [goods leave while stock is back on sale] | `CancelOrderWithProviders.php:37`, `ShipmentFulfillment.php:33` |
| WithdrawnStockComesBack | Once a cancel has played out, a cancelled order's parcel no courier carries (closed locally or withdrawn by its provider) has its stock back. [units lost from sale, cost of goods charged for nothing] | `ReturnWithdrawnParcelStock`, `CancelOrderWithProviders.php:203` |
| StockBackOnlyWhenCancelled | Reserved stock goes back only for a cancelled order. [a parcel withdrawn while its order stays open puts the order's units on sale] | `ReturnWithdrawnParcelStock` (`OrderRefunds::wasCancelled`) |
| NoBookingLeftBehind | Once a cancel has played out, Komerce holds no live booking of the cancelled order's parcel. [a courier comes for goods that are back on sale] | `CancelShipmentsOnOrderCancelled`, `CancelShipmentBooking` |
| BookingWithdrawnOnce | Komerce is asked to withdraw one booking at most once. [it refuses the second request, and staff read that the booking stands] | `ShipmentFulfillment::withdraw` |
| ParcelSaysWhoHoldsIt | A parcel reads as cancelled when its booking was withdrawn, never while Komerce holds one. [staff hand over goods that are back on sale, or nobody looks for the booking] | `OrderShipment::save` |
| CouponReleasedOnce | An unpaid cancelled order gives its coupon use back at most once. [coupon limit exceeded] | `ReleaseDiscountOnOrderCancelled.php:22` |
| PaidOrderKeepsCoupon | A paid order keeps its coupon use, cancelled or not. [same] | `ReleaseDiscountOnOrderCancelled.php:29` |

## Run it

```sh
python3 .claude/skills/verify-order-payment-races/scripts/check.py
python3 .claude/skills/verify-order-payment-races/scripts/check.py --mutants
```

Needs Java 11 or later and Python 3.8 or later. The first run downloads TLC 1.7.4 into
`~/.cache/oceanmall-formal/` and checks its sha256 (`OCEANMALL_TLC_JAR` names another copy). The
jar never goes into git. Exit 0 means every rule holds (with `--mutants`, every broken variant was
caught). Exit 1 means a rule broke, an anchor is missing, or a mutant was missed. Exit 2 means TLC
or Java could not run. `--out DIR` keeps the generated specs, configs and TLC output.
Both runs start three TLC processes at once, each with up to 2 GB of memory, and take under a minute; with a guard missing the check also searches a counterexample per
provider, which took four minutes.

Last run, 2026-12-26, TLC 1.7.4 (pinned jar), no database: every anchor found, the default
check exits 0. Payment API and QRISLY hold all 17 rules (1,141,024 distinct states each), manual
holds all 17 (28,254). `--mutants` exits 0 with 27 of 27 caught.

How it stays tied to the code: `scripts/anchors.tsv` lists, for each guard the model assumes
(the row lock in MarkOrderPaid, the payment lock, the coupon checks, and so on), the code that
implements it. `check.py` switches a guard off in the model when its code no longer matches, so
deleting a guard in the code makes the check fail with a counterexample. `--mutants` switches
guards off one at a time from `scripts/mutants.tsv` and checks that the named rule breaks. Run it
after any edit to the model or the anchors: it proves each rule can still fail. An anchor proves
the guard's code is still there, not that it still runs where the model says; the sync commit
below is the second check for that.

## Does my change touch this?

Yes if the diff touches a file below. The last column is where the model stands for it.

| Code | Model actions and guards |
|---|---|
| `app/Actions/Orders/MarkOrderPaid.php` `handle`, `isClosed`, `holdsCapture` | `MarkPaidVerdict`, `ApplyMarkPaid`, `WebhookLock`, `CancelReconcileLock`, `RetryReconcileLock`; MarkPaidLocks, MarkPaidRefusesClosed |
| `app/Integrations/Komerce/Actions/Payment/MarkOrderPaidFromKomerce.php` `handle`, `recordDoublePayment`, `handleCancelledOrder` | `WebhookRead`, `WebhookRetrieve`, `ReadDisputes`, `DisputesAfter`; LateCaptureIsDisputed |
| `app/Actions/Cpanel/VerifyPaymentProof.php` `approve` | `ProofApprovalStarts`, `ProofApprovalLock` (only its MarkOrderPaid call; the proof row's status is not modeled) |
| `app/Actions/Orders/RecordOrderRefund.php` `handle` | `StaffRefunds` |
| `app/Integrations/Komerce/Http/Controllers/KomercePaymentWebhookController.php`, `KomerceQrislyWebhookController.php` | `WebhookArrives` (a 503 is not modeled: see bounds) |
| `app/Actions/Orders/CancelOrderWithProviders.php` `handle`, `cancel` | `StaffStarts`, `CancelTakesLock`, `CancelLocal`, `ApplyCancel`, `StaffCancelsPaid`; AutoCancelRefusesPaid, CancelLocksOrder, CancelHoldsPaymentLock |
| `app/Integrations/Komerce/Actions/Payment/CancelUnpaidKomerceOrder.php` `handle` | `CancelReconciles`, `CancelRefresh`, `CancelFailsTxns` |
| `app/Console/Commands/ExpireUnpaidOrders.php` `handle` | `ExpiryStarts`, `CancelTakesLock`; CancelHoldsPaymentLock |
| `app/Actions/Orders/RetryOrderPayment.php`, `app/Payment/OrderPaymentLock.php` | `RetryStarts`, `RetryEnds`, `lockHolder`; RetryHoldsPaymentLock |
| `app/Integrations/Komerce/Actions/Payment/RetryKomercePayment.php` `handle`, `closePreviousCharges` | `RetryRetrievesPrev`, `RetryReconcileLock`, `RetryMarksFailed`; RetryRefusesPayableCharge, RetryRechecksOrder |
| `app/Integrations/Komerce/Actions/Payment/CreateKomercePayment.php` `handle` | `RetryCreatesCharge`, `RetryPersists`; RetryPersistRechecksOrder |
| `app/Listeners/ReleaseDiscountOnOrderCancelled.php`, `CancelShipmentsOnOrderCancelled.php` | `OrderCancelledListeners`; CouponReleaseChecksPaid, CouponReleaseOnce |
| `app/Actions/Stock/ReleaseOrderShipmentStock.php` | `ApplyCancel` (stock part), `WithdrawnParcelReturnsStock`; CancelLocksOrder, CancelReleasesStaleParcels, WithdrawLocksOrder |
| `app/Actions/Stock/ReturnWithdrawnParcelStock.php`, `app/Observers/OrderShipmentObserver.php` `updated`, `app/Models/OrderShipment.php` `save`, `app/Shipping/ParcelHandover.php` `withdrawnBeforePickup`, `waitsForCourier` | `Withdrawn`, `WithdrawnParcelReturnsStock`, `ProviderWithdrawsOpenParcel`; WithdrawReturnsStock, WithdrawLocksOrder, WithdrawChecksCancelled |
| `app/Shipping/ShipmentFulfillment.php`, `app/Integrations/Komerce/Services/KomerceDeliveryFulfillment.php` `execute`, `app/Actions/Shipping/DispatchShipmentFulfillment.php` | `FulfilStarts` through `FulfilPickupPersists`; FulfilRechecksOrder |
| `app/Shipping/ShipmentFulfillment.php` `withdraw`, `app/Listeners/CancelShipmentsOnOrderCancelled.php` `handle`, `app/Jobs/CancelShipmentBooking.php`, `app/Integrations/Komerce/Actions/Shipping/CancelKomerceDelivery.php` `cancelShipment`, `app/Models/OrderShipment.php` `save` | `OrderCancelledListeners`, `QueuedWithdrawal`, `WithdrawalConfirmed`, `StaffRepeatCancel`, `FulfilStorePersists`; WithdrawWaitsItsTurn, LandedBookingReopens |
| `app/Models/OrderShipment.php` `save`, `onto`, `app/Actions/Shipping/NormalizeShipmentStatus.php` `shouldTransition`, `app/Integrations/Komerce/Actions/Shipping/ReconcileKomerceShipment.php` | `FulfilPickupPersists`, `TrackingAnswers`, `TrackingPersists`; ParcelNeverGoesBack |

**Sync commit: `c095516d`**, plus the 2026-12-25 fixes to refunds, disputes and the cancel's
refund ticket (one transaction each, no new step in the model), plus the 2026-12-26 commit
"fix(orders): a cancelled order gets back the stock of a parcel its courier withdrew" (QA ISSUE-4:
the withdrawal step and the open-order withdrawal), plus the review-3 fixes of the same day (the cancel
gives back every parcel withdrawn before it; the save that cancels a parcel judges "before pickup"
from the stored row), plus the Codex review fixes of that evening (S1-S6: the cancel closes the
parcels no provider holds, and one path gives units back, per parcel withdrawn before pickup; a
booking without its resi waits for its provider like one with it). `c095516d` removed the remote
cancel (Komerce publishes no cancel endpoint: a charge paid after the cancel becomes a dispute)
and made pay again refuse while an earlier charge can still be paid (`RetryRefusesPayableCharge`).
The model starts with a configured provider and an issued charge (or a manual
proof); it does not model the scheduler's local-only grace/no-initiation
branches changed in `8a0ec3b`. Failed read-backs and dispute-storage failures
also remain outside the model.
`PastStoredExpiry` admits a charge that settled remotely before the deadline
but is still locally pending when the job runs. The model does not measure
elapsed time. `ExpiryChecksEligibility` anchors the scheduler's explicit
intent, its forwarding by Komerce, and the final locked write. Its mutant
retains the older paid-only guard; a fully refunded order still witnesses
the stronger invariant's failure without the new guard. Processing/Pending
and New/Refunded are also checked independently in PHP fixtures.
The command/ledger and two-session evidence for those boundaries is L6-17/18.
When `git diff c095516d -- <files above>` is not empty, read the change against the model before
trusting a pass, and move this commit forward only after you have confirmed that the model still
describes the code at the new commit.

## When it fails

1. **Missing anchor.** The code that implements a guard changed shape. Read the change. If the
   guard still exists, update its regex in `anchors.tsv`, confirm the model action still
   describes the new code, and rerun with `--mutants`. If the guard is gone, the counterexample
   the check prints is what the code now allows: treat it as step 2.
2. **A rule broke.** Read the result with the pstack `/statechart` skill: give it the spec and the
   rule's config that the check printed (they sit under `--out`), with
   `model/statechart-view.mjs` as the view. It explains the shortest path to the bug in plain
   words. The check also prints the path as numbered steps in the code's names.
3. **Real bug or modeling error?** Replay the path on the real code, one process per actor and one
   step per action, against PostgreSQL: `scripts/qa/l6/` does this (`servers.sh up`, then a script
   in `scripts/qa/l6/scenarios/` modelled on `L6-08-expiry-vs-retry.sh`; gates hold a Komerce call
   or an SQL statement open so the steps happen in the model's order). A path that does not
   happen on the real code means the model is wrong until shown otherwise: find the action whose
   comment does not match its code and fix the model, not the rule.
4. **Never weaken a rule or drop a guard to get a pass.** A finding is reported with its
   counterexample in the code's words. Change product code only when asked to fix it.

## Updating the model for an intended change

Edit the actions in `model/OrderPaymentRaces.tla` that the coverage table names, keep each action
one indivisible step of the code (one locked transaction, one unlocked read, or one HTTP call),
and keep the comment above it pointing at the code. A new guard gets a constant, rows in
`anchors.tsv`, and a mutant in `mutants.tsv` that breaks a rule without it. Then run the check,
the mutants, and move the sync commit.

## Bounds and assumptions

- One order. Two Komerce charges (the checkout charge and one "pay again"), or for `manual`
  two uploaded transfer proofs. Each paid callback can be delivered twice. One expiry run, one
  staff or customer cancel, one retry, one fulfilment, up to two staff refunds (partial, then
  full). Both cancellers are on; `Provider` is `payment_api` (VA and Payment API QRIS),
  `qrisly` and `manual` (bank transfer and proof).
- One parcel. A split order (a parcel withdrawn while the order is open next to a live one, a
  reship or a parcel shipped by hand that took units over) is not modeled, nor is which warehouse
  a unit goes back to: those are PHP tests (`WithdrawnParcelStockTest`).
- The default check uses `StrictTiming = TRUE`: refunds may land during the
  provider round trip as well as before or after it. Mutation controls isolate
  removal of each guard by excluding that already-known failure, except the
  final control which checks the finding on unchanged guards. The exclusion
  covers only the create call (`pcR = "create"`). A refund after Komerce
  answers is allowed in the controls too, because the save re-checks under
  the row lock (RetryPersistRechecksOrder).
- Each action is atomic. Database transactions under `lockForUpdate` are one step; every HTTP
  call to Komerce is its own step, which is where other processes interleave.
- Komerce answers every call, never errors or times out, and its status reads
  are fresh. Real cached, stale and failed responses are outside this proof.
- A customer pays only a charge the app showed them. A VA cannot be paid after its expiry.
- No courier scan: a parcel the model books is never collected, so every withdrawal is before
  pickup (`ParcelHandover::withdrawnBeforePickup`, which `OrderShipment::save` records from the
  row as stored, under its lock). The collected case, and a scan recorded while a provider's
  cancel call is in flight, are PHP tests (`WithdrawnParcelStockTest`).
- Komerce accepts every cancel request for a live booking, and the driver is on. A refused or
  unsendable request is not modeled: staff read an order note (`NoteStockStillOut`,
  `KomerceFulfilmentSafetyTest`, `KiriminAjaFulfilmentSafetyTest`, `WithdrawnParcelStockTest`).
  An answer older than a scan (a pickup answer after a tracking sync stored "in transit") and a
  staff move of a parcel being booked are PHP tests too.
- Cache locks never expire under a live holder (`OrderPaymentLock` lasts 120 s, the Komerce retry
  lock 15 s, the fulfilment lock 600 s).
- PostgreSQL READ COMMITTED with row locks; SQLite (tests) serialises writers and shows none of
  this.

## What it does not cover

Returns, COD, refund amounts (a refund is a status change here), the proof row's own status
(lane L2 owns `VerifyPaymentProof`), amount mismatches, Xendit and Midtrans
(they share the generic lock and `MarkOrderPaid` but their own steps are not modeled), stock
across two orders (checkout reserves under the product row lock, `LockingStockReserver`, and is
probed in `scripts/qa/l6/scenarios/`), coupon limits across orders (`CreateOrderFromCartAction`
reserves under the discount row lock), Komerce HTTP failures, worker crashes, and the
`KomerceCapabilities` cache. A pass covers this model within these bounds, not the whole system.

## Findings so far

- D-L6-01, fixed in `cb56d8e`: "pay again" opened a new charge on an order a concurrent cancel
  had voided (NoChargeForClosedOrder, VoidedOrderHasNoPayableCharge). Replay:
  `scripts/qa/l6/scenarios/L6-08-expiry-vs-retry.sh`.
- D-L6-02, fixed in `c2643ad`: with QRISLY, a second paid QR that lost the order lock was
  answered 200 and recorded nowhere (EveryCaptureAccounted); a partially refunded order was
  marked paid again by a late capture (RefundedOrderNeverRepaid). Replay:
  `scripts/qa/l6/scenarios/L6-09-qrisly-lost-capture.sh`.
- D-L6-03, fixed in `8b0da3d`: with QRISLY, pay again opened a new QR for an order paid and
  refunded while it ran (NoChargeForClosedOrder). Replay:
  `scripts/qa/l6/scenarios/L6-10-qrisly-retry-vs-refund.sh`.
- D-L6-04, closed by `c095516d`: with QRISLY the old QR could settle and the sale be refunded
  while pay again waited for Komerce, which then opened a QR for a refunded order. Pay again now
  refuses while the old QR can still be paid, so no payment can land on it meanwhile. The mutant
  `refund-inside-retry-gap` switches that refusal off and shows the old path.
- Withdrawn by `c095516d`: `VoidedOrderHasNoPayableCharge` (a cancelled order leaves no charge
  the customer can still pay) no longer holds and is no longer a rule. Komerce publishes no
  cancel endpoint, so a VA or QR issued before the cancel stays payable at the provider until it
  expires. The app stops showing it, and money that lands on it anyway is a payment dispute
  staff pay back (EveryCaptureAccounted). A green run says nothing about the old guarantee.
- D-L6-06 and D-L6-07: an unverifiable secondary charge was acknowledged, and
  a duplicate of an already-refunded capture could raise a false late-payment
  dispute. Application regressions cover these: the model does not simulate
  provider outages or distinguish the financial impact of dispute types.

Read the results with pstack `/statechart` (also on a passing run to see the
state transitions). Use `/maintain-formal-verification-skill` after upstream
changes if this model has not been rechecked.
