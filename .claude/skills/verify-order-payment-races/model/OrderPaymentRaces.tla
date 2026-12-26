--------------------------- MODULE OrderPaymentRaces ---------------------------
(***************************************************************************)
(* One OceanMall order paid through Komerce, raced by every process that   *)
(* changes its money, stock, coupon or parcel state.                        *)
(*                                                                         *)
(* Each action below is one step the code takes without another process   *)
(* seeing it half done: one database transaction under the order row lock, *)
(* one unlocked read, or one HTTP call to Komerce. The comment above each   *)
(* action names the code it stands for. SKILL.md holds the full coverage    *)
(* table with file:line and the commit it was last confirmed at.            *)
(*                                                                         *)
(* Left out on purpose (see SKILL.md "What this does not cover"): HTTP     *)
(* errors and timeouts, worker crashes, cache-lock expiry, amount           *)
(* mismatches, refunds, COD, manual payment, more than one order.          *)
(***************************************************************************)
EXTENDS Naturals, FiniteSets

CONSTANTS
    Provider,                 \* "payment_api" (VA / QRIS via Payment API), "qrisly", or "manual" (bank transfer + proof)
    Cancellers,               \* which of {"expiry", "staff"} run: orders:expire-unpaid, staff / customer cancel
    \* One switch per guard the code has. scripts/check.sh sets each from an
    \* anchor in the code, so removing the guard in the code turns it off here.
    MarkPaidLocks,            \* MarkOrderPaid checks and writes under one order row lock
    MarkPaidRefusesClosed,    \* MarkOrderPaid refuses a cancelled / voided / refunded order
    MarkPaidKeepsRefunds,     \* MarkOrderPaid treats a partially refunded order as paid (holdsCapture)
    AutoCancelRefusesPaid,    \* CancelOrderWithProviders: an automatic cancel never cancels an order paid meanwhile
    ExpiryChecksEligibility,
    CancelLocksOrder,         \* CancelOrderWithProviders re-reads the order under lockForUpdate before it cancels
    CouponReleaseChecksPaid,  \* ReleaseDiscountOnOrderCancelled keeps a paid order's use
    CouponReleaseOnce,        \* ... and gives it back once (discount_id cleared)
    FulfilRechecksOrder,      \* ShipmentFulfillment::assertEligible before each booking call
    RetryHoldsPaymentLock,    \* RetryOrderPayment holds OrderPaymentLock and re-reads the order
    RetryRefusesPayableCharge, \* RetryKomercePayment opens no charge next to one the customer can still pay
    RetryRechecksOrder,       \* RetryKomercePayment refuses, after closing the old charge, an order paid, refunded or closed meanwhile
    RetryPersistRechecksOrder, \* CreateKomercePayment saves the new charge only for an order still open under its row lock
    CancelHoldsPaymentLock,   \* staff / customer cancel and orders:expire-unpaid hold OrderPaymentLock and re-read the order
    LateCaptureIsDisputed,    \* MarkOrderPaidFromKomerce records a paid charge that is not the order's capture as a dispute
    CancelReleasesStaleParcels, \* CancelOrderWithProviders gives back, inside its transaction, every parcel withdrawn before pickup so far
    WithdrawReturnsStock,     \* OrderShipment::save marks a parcel cancelled before pickup; OrderShipmentObserver hands it to ReturnWithdrawnParcelStock
    WithdrawLocksOrder,       \* ReturnWithdrawnParcelStock reads the release markers under the order row lock
    WithdrawChecksCancelled,  \* ReturnWithdrawnParcelStock releases only for a cancelled order
    WithdrawWaitsItsTurn,     \* ShipmentFulfillment: a parcel is booked or withdrawn by one process at a time; a cancel that has to wait is queued
    ParcelNeverGoesBack,      \* OrderShipment::save puts an answer onto the row as stored, never out of cancelled
    LandedBookingReopens,     \* OrderShipment::save opens a closed parcel again when a booking lands on it
    StrictTiming              \* FALSE: a staff refund never lands inside pay again's create call (see StaffRefunds)

ASSUME Provider \in {"payment_api", "qrisly", "manual"}
ASSUME Cancellers \subseteq {"expiry", "staff"}

Charges == {1, 2}                         \* the checkout charge and one "pay again" charge
Deliveries == Charges \X {1, 2}           \* Komerce may deliver each paid callback twice
Proofs == {1, 2}                          \* manual transfer: two proofs the customer uploaded
Komerce == Provider # "manual"
NoCharge == 0

VARIABLES
    status,          \* orders.status: "new" | "processing" | "cancelled"
    pay,             \* orders.payment_status: "pending" | "paid" | "partially_refunded" | "refunded" | "voided"
    ref,             \* orders.metadata komerce.payment_ref: the charge the customer is shown
    remote,          \* Komerce's view of each charge
    txn,             \* payment_transactions row per charge
    disputes,        \* charges with a payment_disputes row (paid after cancel, double payment)
    acked,           \* paid callbacks answered 200: Komerce never sends them again
    paidEvents,      \* times Shopper's OrderPaid was fired
    cancelEvents,    \* OrderCancelled events whose listeners have not run yet
    stockReleases,   \* times the reserved stock went back to the warehouse
    discountHeld,    \* orders.discount_id is still set
    couponUse,       \* this order's share of discounts.total_use
    couponReleases,  \* times ReleaseDiscountOnOrderCancelled decremented total_use
    parcel,          \* the warehouse shipment: [booking, extRef, awb, cancelled, withdrawn]
                     \*   withdrawn: metadata.komerce.cancelled_at
    ask,             \* the cancel requests to Komerce: [inFlight, queued, sent, repeated]
                     \*   queued: a CancelShipmentBooking job waits; sent: requests for a booking Komerce had not cancelled itself;
                     \*   repeated: staff pressed cancel again
    withdrawals,     \* ReturnWithdrawnParcelStock runs scheduled after commit, not yet run
    lockHolder,      \* holder of Cache::lock('komerce:retry:{order}')
    proofTxn,        \* manual: the payment_transactions capture of each proof, if any
    refunds,         \* refunds staff recorded (RecordOrderRefund)
    pcW, pcC, snap, pcR, prevR, pcF, pcP,
    ghost            \* history flags the invariants read

vars == <<status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
          stockReleases, discountHeld, couponUse, couponReleases, parcel, ask, withdrawals, lockHolder,
          proofTxn, refunds, pcW, pcC, snap, pcR, prevR, pcF, pcP, ghost>>

Closed == status = "cancelled" \/ pay \in {"voided", "refunded"}      \* MarkOrderPaid::isClosed

\* MarkOrderPaid::holdsCapture: the order was paid already.
HoldsCapture == pay = "paid" \/ (MarkPaidKeepsRefunds /\ pay = "partially_refunded")

\* Money was taken at some point (ReleaseDiscountOnOrderCancelled, the cancel's
\* void rule, handleCancelledOrder).
MoneyTaken == pay \in {"paid", "partially_refunded", "refunded"}

AwaitingPayment == status = "new" /\ pay = "pending"

PastStoredExpiry == remote[ref] \in {"expired", "paid"}

Init ==
    /\ status = "new" /\ pay = "pending" /\ ref = 1
    /\ remote = [c \in Charges |-> IF c = 1 /\ Komerce THEN "pending" ELSE "none"]
    /\ txn = [c \in Charges |-> IF c = 1 /\ Komerce THEN "pending" ELSE "none"]
    /\ proofTxn = [p \in Proofs |-> "none"]
    /\ refunds = 0
    /\ disputes = {} /\ acked = {}
    /\ paidEvents = 0 /\ cancelEvents = 0 /\ stockReleases = 0
    /\ discountHeld = TRUE /\ couponUse = 1 /\ couponReleases = 0
    /\ parcel = [booking |-> "none", extRef |-> FALSE, awb |-> FALSE, cancelled |-> FALSE, withdrawn |-> FALSE]
    /\ ask = [inFlight |-> FALSE, queued |-> FALSE, sent |-> 0, repeated |-> FALSE, scan |-> "none"]
    /\ withdrawals = 0
    /\ lockHolder = "none"
    /\ pcW = [d \in Deliveries |-> "idle"]
    /\ pcC = [a \in Cancellers |-> "idle"]
    /\ snap = [a \in Cancellers |-> NoCharge]
    /\ pcR = "idle" /\ prevR = NoCharge
    /\ pcF = "idle"
    /\ pcP = [p \in Proofs |-> "idle"]
    /\ ghost = [paidWhileClosed |-> FALSE, autoCancelledPaid |-> FALSE,
                expiryCancelledIneligible |-> FALSE,
                chargeForClosed |-> FALSE, repaidAfterRefund |-> FALSE]

-----------------------------------------------------------------------------
(* The customer and Komerce *)

\* The customer pays a charge Komerce still accepts. They learn a charge's VA
\* number / QR only from the app: charge 2 once the retry saved it (ref = 2).
CustomerPays(c) ==
    /\ Komerce
    /\ remote[c] = "pending"
    /\ c = 1 \/ ref = 2
    /\ remote' = [remote EXCEPT ![c] = "paid"]
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   lockHolder, pcW, pcC, snap, pcR, prevR, pcF, ghost>>

\* The VA / QR passes its expiry_date: the bank no longer takes it.
ChargeExpires(c) ==
    /\ remote[c] = "pending"
    /\ remote' = [remote EXCEPT ![c] = "expired"]
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   lockHolder, pcW, pcC, snap, pcR, prevR, pcF, ghost>>

-----------------------------------------------------------------------------
(* MarkOrderPaid::handle: the provider-neutral paid step, shared by the
   webhook, the expiry reconcile and the retry reconcile. One transaction
   under lockForUpdate on the order. Returns the verdict. *)

MarkPaidVerdict(c) ==
    IF MarkPaidRefusesClosed /\ Closed THEN "cancelled_order"
    ELSE IF HoldsCapture THEN "already_processed"
    ELSE "handled"

\* The writes MarkOrderPaid makes on "handled".
ApplyMarkPaid(c) ==
    /\ pay' = "paid"
    /\ status' = IF status = "new" THEN "processing" ELSE status
    /\ txn' = [txn EXCEPT ![c] = "captured"]
    /\ paidEvents' = paidEvents + 1
    /\ ghost' = [ghost EXCEPT !.paidWhileClosed = @ \/ Closed,
                              !.repaidAfterRefund = @ \/ pay \in {"partially_refunded", "refunded"}]

\* MarkOrderPaidFromKomerce::handle after MarkOrderPaid answered: a paid
\* charge that cannot settle this order becomes a dispute row.
DisputesAfter(c, verdict) ==
    IF verdict = "cancelled_order" /\ ~MoneyTaken THEN disputes \cup {c}
    ELSE IF verdict = "cancelled_order" /\ LateCaptureIsDisputed /\ txn[c] # "captured" THEN disputes \cup {c}
    ELSE IF verdict = "already_processed" /\ LateCaptureIsDisputed /\ txn[c] # "captured"
         THEN disputes \cup {c}
    ELSE disputes

\* MarkOrderPaidFromKomerce lines 71-112 on its unlocked read of a closed or
\* paid order, for a charge Komerce reports paid: a closed unpaid order alerts
\* paid after cancel (182-199); an open paid order records a charge that is
\* not its capture as a double payment (75-108); a closed paid order records
\* nothing (188-190) unless LateCaptureIsDisputed.
ReadDisputes(c) ==
    IF remote[c] # "paid" THEN disputes
    ELSE IF Closed /\ ~MoneyTaken THEN disputes \cup {c}
    ELSE IF (HoldsCapture \/ MoneyTaken) /\ txn[c] # "captured" /\ (~Closed \/ LateCaptureIsDisputed)
         THEN disputes \cup {c}
    ELSE disputes

-----------------------------------------------------------------------------
(* KomercePaymentWebhookController -> MarkOrderPaidFromKomerce::handle, one
   process per delivery of a paid callback. *)

WebhookArrives(d) ==
    /\ pcW[d] = "idle"
    /\ remote[d[1]] = "paid"
    /\ d[1] \notin acked
    /\ pcW' = [pcW EXCEPT ![d] = "read"]
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   lockHolder, pcC, snap, pcR, prevR, pcF, ghost>>

\* Unlocked read of the order (lines 51-112). A closed or paid order ends
\* here with ReadDisputes, and the callback is acknowledged.
WebhookRead(d) ==
    LET c == d[1] IN
    /\ pcW[d] = "read"
    /\ IF Closed \/ HoldsCapture
          THEN /\ disputes' = ReadDisputes(c)
               /\ acked' = acked \cup {c}
               /\ pcW' = [pcW EXCEPT ![d] = "done"]
       ELSE /\ pcW' = [pcW EXCEPT ![d] = "retrieve"]
            /\ UNCHANGED <<disputes, acked>>
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, remote, txn, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   lockHolder, pcC, snap, pcR, prevR, pcF, ghost>>

\* The status read back from Komerce (line 114). A paid charge stays paid, so
\* it always answers "captured"; the step exists because the HTTP round trip
\* is where other processes run.
WebhookRetrieve(d) ==
    /\ pcW[d] = "retrieve"
    /\ pcW' = [pcW EXCEPT ![d] = IF MarkPaidLocks THEN "lock" ELSE "check"]
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   lockHolder, pcC, snap, pcR, prevR, pcF, ghost>>

\* MarkOrderPaid under the order lock (lines 130-174).
WebhookLock(d) ==
    LET c == d[1]
        v == MarkPaidVerdict(c) IN
    /\ pcW[d] = "lock"
    /\ IF v = "handled" THEN ApplyMarkPaid(c)
       ELSE UNCHANGED <<pay, status, txn, paidEvents, ghost>>
    /\ disputes' = DisputesAfter(c, v)
    /\ acked' = acked \cup {c}
    /\ pcW' = [pcW EXCEPT ![d] = "done"]
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, ref, remote, cancelEvents, stockReleases, discountHeld, couponUse,
                   couponReleases, parcel, withdrawals, lockHolder, pcC, snap, pcR, prevR, pcF>>

\* Broken variant only (MarkPaidLocks = FALSE): the check and the write are
\* two steps, as they would be without lockForUpdate.
WebhookCheck(d) ==
    LET c == d[1]
        v == MarkPaidVerdict(c) IN
    /\ pcW[d] = "check"
    /\ IF v = "handled"
          THEN /\ pcW' = [pcW EXCEPT ![d] = "write"]
               /\ UNCHANGED <<disputes, acked>>
          ELSE /\ disputes' = DisputesAfter(c, v)
               /\ acked' = acked \cup {c}
               /\ pcW' = [pcW EXCEPT ![d] = "done"]
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, remote, txn, paidEvents, cancelEvents, stockReleases,
                   discountHeld, couponUse, couponReleases, parcel, withdrawals, lockHolder,
                   pcC, snap, pcR, prevR, pcF, ghost>>

WebhookWrite(d) ==
    LET c == d[1] IN
    /\ pcW[d] = "write"
    /\ ApplyMarkPaid(c)
    /\ acked' = acked \cup {c}
    /\ pcW' = [pcW EXCEPT ![d] = "done"]
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, ref, remote, disputes, cancelEvents, stockReleases, discountHeld,
                   couponUse, couponReleases, parcel, withdrawals, lockHolder, pcC, snap, pcR, prevR, pcF>>

-----------------------------------------------------------------------------
(* Cancelling an unpaid order: orders:expire-unpaid (ExpireUnpaidOrders ->
   KomerceDriver::expireUnpaidOrder) and staff / customer cancel
   (CancelOrderWithProviders::handle -> the same driver call) both run
   CancelUnpaidKomerceOrder::handle on an order object read earlier. *)

\* ExpireUnpaidOrders lines 71-84: the order list is read once, and the expiry
\* comes from that stale object's metadata (paymentExpiresAt).
ExpiryStarts ==
    /\ "expiry" \in Cancellers
    /\ Komerce
    /\ pcC["expiry"] = "idle"
    /\ status = "new" /\ pay = "pending"
    /\ PastStoredExpiry
    /\ snap' = [snap EXCEPT !["expiry"] = ref]
    /\ pcC' = [pcC EXCEPT !["expiry"] = IF CancelHoldsPaymentLock THEN "lock" ELSE "reconcile"]
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, pcW, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   lockHolder, pcR, prevR, pcF, ghost>>

\* Staff (cpanel OrderDetail::cancelOrderAction) or the customer
\* (CancelCustomerOrder) cancels, CancelOrderWithProviders::handle lines 63-99.
\* $paid is read from the stale order object; a cancelled order fires
\* OrderCancelled once more (63-64).
StaffStarts ==
    /\ "staff" \in Cancellers
    /\ pcC["staff"] = "idle"
    /\ IF status = "cancelled"
          THEN /\ cancelEvents' = cancelEvents + 1
               /\ pcC' = [pcC EXCEPT !["staff"] = "done"]
               /\ UNCHANGED snap
       ELSE IF CancelHoldsPaymentLock
          THEN /\ pcC' = [pcC EXCEPT !["staff"] = "lock"]
               /\ UNCHANGED <<snap, cancelEvents>>
       ELSE IF pay = "paid"
          THEN /\ pcC' = [pcC EXCEPT !["staff"] = "paidcancel"]
               /\ UNCHANGED <<snap, cancelEvents>>
       ELSE /\ snap' = [snap EXCEPT !["staff"] = ref]
            /\ pcC' = [pcC EXCEPT !["staff"] = IF Komerce THEN "reconcile" ELSE "local"]
            /\ UNCHANGED cancelEvents
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, pcW, status, pay, ref, remote, txn, disputes, acked, paidEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   lockHolder, pcR, prevR, pcF, ghost>>

\* The fix (CancelHoldsPaymentLock): take the order's payment lock, or give
\* up so the next run / the staff member tries again, then decide on the
\* order read after the lock: its current charge, paid or not, and for the
\* expiry whether that charge is past its expiry.
CancelTakesLock(a) ==
    /\ pcC[a] = "lock"
    /\ IF lockHolder = "none"
          THEN /\ lockHolder' = a
               /\ snap' = [snap EXCEPT ![a] = ref]
               \* The fresh order decides again: still open, and for the expiry
               \* still past the expiry of the charge it holds now.
               /\ pcC' = [pcC EXCEPT ![a] =
                      CASE status = "cancelled" -> "unlock"
                        [] pay = "paid" /\ a = "staff" -> "paidcancel"
                        [] pay = "paid" -> "unlock"
                        [] a = "expiry" /\ (~AwaitingPayment \/ ~PastStoredExpiry) -> "unlock"
                        [] ~Komerce -> "local"
                        [] OTHER -> "reconcile"]
          ELSE /\ pcC' = [pcC EXCEPT ![a] = "done"]
               /\ UNCHANGED <<lockHolder, snap>>
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, pcW, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   pcR, prevR, pcF, ghost>>

\* CancelUnpaidKomerceOrder lines 47-58 -> SyncKomercePaymentStatus::reconcile
\* -> MarkOrderPaidFromKomerce::handle(snapshot charge): a fresh read of the
\* order, then the status read back from Komerce. Paid and closed only ever
\* stay so, so folding the read into the HTTP step loses no interleaving.
CancelReconciles(a) ==
    LET c == snap[a] IN
    /\ pcC[a] = "reconcile"
    /\ IF Closed           \* cancelled_order / paid_after_cancel: the cancel goes on
          THEN /\ disputes' = ReadDisputes(c)
               /\ pcC' = [pcC EXCEPT ![a] = "refresh"]
       ELSE IF HoldsCapture   \* already_processed: not cancelled
          THEN /\ disputes' = ReadDisputes(c)
               /\ pcC' = [pcC EXCEPT ![a] = "unlock"]
       ELSE IF remote[c] = "paid"
          THEN /\ pcC' = [pcC EXCEPT ![a] = "reconcilelock"]
               /\ UNCHANGED disputes
       ELSE /\ pcC' = [pcC EXCEPT ![a] = "refresh"]
            /\ UNCHANGED disputes
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, pcW, status, pay, ref, remote, txn, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   lockHolder, snap, pcR, prevR, pcF, ghost>>

\* The reconcile's MarkOrderPaid (same transaction as the webhook's).
CancelReconcileLock(a) ==
    LET c == snap[a]
        v == MarkPaidVerdict(c) IN
    /\ pcC[a] = "reconcilelock"
    /\ IF v = "handled" THEN ApplyMarkPaid(c)
       ELSE UNCHANGED <<pay, status, txn, paidEvents, ghost>>
    /\ disputes' = DisputesAfter(c, v)
    \* handled / already_processed stop the cancel (line 55); paid_after_cancel goes on.
    /\ pcC' = [pcC EXCEPT ![a] = IF v = "cancelled_order" THEN "refresh" ELSE "unlock"]
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, pcW, ref, remote, acked, cancelEvents, stockReleases, discountHeld, couponUse,
                   couponReleases, parcel, withdrawals, lockHolder, snap, pcR, prevR, pcF>>

\* Komerce publishes no cancel endpoint: the charge stays open there until it
\* expires, and one paid after the cancel becomes a dispute (EveryCaptureAccounted).
\* Lines 86-97: refresh, stop if paid or cancelled meanwhile.
CancelRefresh(a) ==
    /\ pcC[a] = "refresh"
    /\ pcC' = [pcC EXCEPT ![a] = IF pay = "paid" \/ status = "cancelled" THEN "unlock" ELSE "local"]
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, pcW, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   lockHolder, snap, pcR, prevR, pcF, ghost>>

\* CancelOrderWithProviders::closeUnshippedLocalShipments: the cancel closes a
\* parcel no provider holds and no resi stands for. OrderShipment::save marks
\* it as withdrawn before pickup, like one its provider withdrew. A provider
\* booking, with or without its resi, stays live until the provider cancels it.
AfterLocalClose ==
    IF ~parcel.cancelled /\ ~parcel.awb /\ ~parcel.extRef
       THEN [parcel EXCEPT !.cancelled = TRUE] ELSE parcel

\* OrderShipmentObserver::updated: saving a parcel cancelled before pickup
\* (OrderShipment::save marks it so) schedules ReturnWithdrawnParcelStock
\* after commit (the model has no courier scan, so every cancel is before
\* pickup).
Withdrawn(newParcel) ==
    IF WithdrawReturnsStock /\ ~parcel.cancelled /\ newParcel.cancelled
       THEN withdrawals + 1 ELSE withdrawals

\* The writes of CancelOrderWithProviders' transaction: void an unpaid
\* payment, close a parcel no provider holds, give the units of every parcel
\* withdrawn before pickup back once (ReturnWithdrawnParcelStock::
\* forCancelledOrder), fire OrderCancelled after commit. A split order is
\* WithdrawnParcelStockTest's.
ApplyCancel(voidPayment) ==
    /\ status' = "cancelled"
    /\ pay' = IF voidPayment /\ ~MoneyTaken THEN "voided" ELSE pay
    /\ parcel' = AfterLocalClose
    \* The release markers are read and written inside the locked transaction;
    \* without the lock two cancels both read them unset.
    /\ stockReleases' = IF /\ CancelReleasesStaleParcels /\ WithdrawReturnsStock
                           /\ parcel'.cancelled
                           /\ ~(CancelLocksOrder /\ stockReleases > 0)
                           THEN stockReleases + 1 ELSE stockReleases
    /\ withdrawals' = Withdrawn(parcel')
    /\ cancelEvents' = cancelEvents + 1

\* CancelOrderWithProviders::handle(throughPaymentProvider: false), lines
\* 101-153, under the order lock: refuses an order paid meanwhile (108-111).
CancelLocal(a) ==
    /\ pcC[a] = "local"
    \* The automatic refusal (108-111) applies to throughPaymentProvider = false:
    \* every Komerce cancel and the expiry. A manual-transfer staff cancel
    \* is throughPaymentProvider = true and keeps a paid order's payment.
    /\ IF (CancelLocksOrder /\ status = "cancelled") \/ (AutoCancelRefusesPaid /\ Komerce /\ pay = "paid")
             \/ (a = "expiry" /\ CancelLocksOrder /\ ExpiryChecksEligibility /\ ~AwaitingPayment)
          THEN /\ pcC' = [pcC EXCEPT ![a] = "unlock"]
               /\ UNCHANGED <<status, pay, stockReleases, parcel, withdrawals, cancelEvents, ghost>>
          ELSE /\ ApplyCancel(TRUE)
               /\ ghost' = [ghost EXCEPT !.autoCancelledPaid = @ \/ (Komerce /\ pay = "paid"),
                                         !.expiryCancelledIneligible = @ \/ (a = "expiry" /\ ~AwaitingPayment)]
               /\ pcC' = [pcC EXCEPT ![a] = "failtxns"]
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, pcW, ref, remote, txn, disputes, acked, paidEvents, discountHeld, couponUse,
                   couponReleases, lockHolder, snap, pcR, prevR, pcF>>

\* CancelUnpaidKomerceOrder lines 70-76: every pending Komerce transaction of
\* the cancelled order is marked failed.
CancelFailsTxns(a) ==
    /\ pcC[a] = "failtxns"
    /\ txn' = [c \in Charges |-> IF txn[c] = "pending" THEN "failed" ELSE txn[c]]
    /\ pcC' = [pcC EXCEPT ![a] = "unlock"]
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, pcW, status, pay, ref, remote, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   lockHolder, snap, pcR, prevR, pcF, ghost>>

CancelEnds(a) ==
    /\ pcC[a] = "unlock"
    /\ lockHolder' = IF lockHolder = a THEN "none" ELSE lockHolder
    /\ pcC' = [pcC EXCEPT ![a] = "done"]
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, pcW, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   snap, pcR, prevR, pcF, ghost>>

\* Staff cancels a paid order: CancelOrderWithProviders' transaction with
\* $paid = TRUE (no void).
StaffCancelsPaid ==
    /\ "staff" \in Cancellers
    /\ pcC["staff"] = "paidcancel"
    /\ IF status = "cancelled"
          THEN UNCHANGED <<status, pay, stockReleases, parcel, withdrawals, cancelEvents>>
          ELSE ApplyCancel(FALSE)
    /\ pcC' = [pcC EXCEPT !["staff"] = "unlock"]
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, pcW, ref, remote, txn, disputes, acked, paidEvents, discountHeld, couponUse,
                   couponReleases, lockHolder, snap, pcR, prevR, pcF, ghost>>

-----------------------------------------------------------------------------
(* The OrderCancelled listeners, one run per fired event:
   ReleaseDiscountOnOrderCancelled (its own locked transaction) and
   CancelShipmentsOnOrderCancelled (the provider cancel). *)
\* ShipmentFulfillment::lockKey: held by run() from the first check of a booking
\* to its last save, and by withdraw() around one cancel request.
\* An answer "labeled" with its AWB, saved: a cancelled parcel keeps its status
\* and the mark that it was withdrawn, whatever the copy being saved was read as.
Labeled(p) == [p EXCEPT !.awb = TRUE, !.cancelled = @ /\ ParcelNeverGoesBack, !.withdrawn = @ /\ ParcelNeverGoesBack]

ParcelLockFree == pcF \in {"idle", "done"} /\ ~ask.inFlight

\* CancelKomerceDelivery::cancelShipment sends the request, unless the parcel
\* says Komerce withdrew the booking already (komerce.cancelled_at). A request
\* for a delivery Komerce cancelled on its own is refused and changes nothing.
Sends(p) == ~p.withdrawn /\ (p.booking \in {"stored", "picked"} \/ ask.inFlight)
Requested(p) == IF Sends(p) THEN [p EXCEPT !.booking = "cancelled"] ELSE p
AskAfter(p, queued) ==
    IF Sends(p) THEN [ask EXCEPT !.inFlight = TRUE, !.sent = @ + 1, !.queued = queued]
                ELSE [ask EXCEPT !.queued = queued]

\* The listeners: the coupon, then CancelShipmentsOnOrderCancelled, which asks
\* the provider of a booked parcel, closes one without a booking, and leaves a
\* parcel another process is booking or withdrawing to the queue.
OrderCancelledListeners ==
    /\ cancelEvents > 0
    /\ cancelEvents' = cancelEvents - 1
    /\ IF /\ (discountHeld \/ ~CouponReleaseOnce)
          /\ (~MoneyTaken \/ ~CouponReleaseChecksPaid)
          THEN /\ couponUse' = IF couponUse > 0 THEN couponUse - 1 ELSE couponUse
               /\ couponReleases' = couponReleases + 1
               /\ discountHeld' = FALSE
          ELSE UNCHANGED <<couponUse, couponReleases, discountHeld>>
    /\ LET booked == parcel.extRef \/ parcel.awb
           closed == IF booked THEN parcel ELSE [parcel EXCEPT !.cancelled = TRUE]
       IN  IF WithdrawWaitsItsTurn /\ ~ParcelLockFree
              THEN /\ parcel' = closed
                   /\ ask' = [ask EXCEPT !.queued = TRUE]
              ELSE /\ parcel' = IF booked THEN Requested(closed) ELSE closed
                   /\ ask' = IF booked THEN AskAfter(closed, ask.queued) ELSE ask
    /\ withdrawals' = Withdrawn(parcel')
    /\ UNCHANGED <<proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, stockReleases,
                   lockHolder, pcW, pcC, snap, pcR, prevR, pcF, ghost>>

\* Komerce confirmed: the driver saves the parcel cancelled.
WithdrawalConfirmed ==
    /\ ask.inFlight
    /\ ask' = [ask EXCEPT !.inFlight = FALSE]
    /\ parcel' = [parcel EXCEPT !.cancelled = TRUE, !.withdrawn = TRUE]
    /\ withdrawals' = Withdrawn(parcel')
    /\ UNCHANGED <<proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents, stockReleases,
                   discountHeld, couponUse, couponReleases, lockHolder, pcW, pcC, snap, pcR, prevR, pcF, ghost>>

\* CancelShipmentBooking, once the parcel is free: reads it again, then asks.
QueuedWithdrawal ==
    /\ ask.queued /\ ParcelLockFree
    /\ parcel' = IF parcel.extRef \/ parcel.awb THEN Requested(parcel) ELSE parcel
    /\ ask' = IF parcel.extRef \/ parcel.awb THEN AskAfter(parcel, FALSE) ELSE [ask EXCEPT !.queued = FALSE]
    /\ UNCHANGED <<proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents, stockReleases,
                   discountHeld, couponUse, couponReleases, withdrawals, lockHolder, pcW, pcC, snap, pcR, prevR, pcF, ghost>>

\* CancelOrderWithProviders on an order cancelled already fires OrderCancelled
\* again. Only for an order that was being booked: elsewhere the event finds
\* nothing left to do.
StaffRepeatCancel ==
    /\ status = "cancelled" /\ ~ask.repeated /\ parcel.booking # "none"
    /\ ask' = [ask EXCEPT !.repeated = TRUE]
    /\ cancelEvents' = cancelEvents + 1
    /\ UNCHANGED <<proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, stockReleases,
                   discountHeld, couponUse, couponReleases, parcel, withdrawals, lockHolder, pcW, pcC, snap, pcR, prevR, pcF, ghost>>

\* A tracking sync asks Komerce for the parcel's detail and gets "labeled"
\* (ReconcileKomerceShipment; the webhook asks the same) ...
TrackingAnswers ==
    /\ ask.scan = "none" /\ parcel.extRef /\ parcel.booking = "picked"
    /\ ask' = [ask EXCEPT !.scan = "answered"]
    /\ UNCHANGED <<proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents, stockReleases,
                   discountHeld, couponUse, couponReleases, parcel, withdrawals, lockHolder, pcW, pcC, snap, pcR, prevR, pcF, ghost>>

\* ... and saves it onto the parcel as it stands by then.
TrackingPersists ==
    /\ ask.scan = "answered"
    /\ ask' = [ask EXCEPT !.scan = "done"]
    /\ parcel' = Labeled(parcel)
    /\ UNCHANGED <<proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents, stockReleases,
                   discountHeld, couponUse, couponReleases, withdrawals, lockHolder, pcW, pcC, snap, pcR, prevR, pcF, ghost>>

-----------------------------------------------------------------------------
(* Customer "pay again": RetryOrderPayment -> RetryKomercePayment::handle,
   at most once (it creates charge 2). *)

\* RetryOrderPayment: OrderPaymentLock (refused while another process holds
\* it), refresh, refuse a paid order; canRetry refuses a cancelled / voided one.
RetryStarts ==
    /\ Komerce
    /\ pcR = "idle"
    /\ RetryHoldsPaymentLock => lockHolder = "none"
    \* PaymentActions::awaitingPayment: not cancelled, payment pending.
    /\ status # "cancelled" /\ pay = "pending"
    /\ lockHolder' = IF RetryHoldsPaymentLock THEN "retry" ELSE lockHolder
    /\ prevR' = ref
    /\ pcR' = "retrieveprev"
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   pcW, pcC, snap, pcF, ghost>>

\* closePreviousCharges: the old charge is read back at the sub-provider that
\* issued it. Paid: MarkOrderPaidFromKomerce settles it. Still payable: the
\* retry is refused. Expired or failed: it may be replaced.
RetryRetrievesPrev ==
    /\ pcR = "retrieveprev"
    /\ pcR' = CASE remote[prevR] = "paid" -> "reconcilelock"
                [] remote[prevR] = "pending" /\ RetryRefusesPayableCharge -> "unlock"
                [] OTHER -> "markfailed"
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   lockHolder, pcW, pcC, snap, prevR, pcF, ghost>>

\* The paid old charge is settled, then the retry is refused (alreadyPaid).
RetryReconcileLock ==
    LET v == MarkPaidVerdict(prevR) IN
    /\ pcR = "reconcilelock"
    /\ IF v = "handled" THEN ApplyMarkPaid(prevR)
       ELSE UNCHANGED <<pay, status, txn, paidEvents, ghost>>
    /\ disputes' = DisputesAfter(prevR, v)
    /\ pcR' = "unlock"
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, ref, remote, acked, cancelEvents, stockReleases, discountHeld, couponUse,
                   couponReleases, parcel, withdrawals, lockHolder, pcW, pcC, snap, prevR, pcF>>

\* markPendingTransactionsFailed (197), then line 65: refresh and refuse an
\* order that holds a capture or was closed meanwhile.
RetryMarksFailed ==
    /\ pcR = "markfailed"
    /\ txn' = [c \in Charges |-> IF txn[c] = "pending" THEN "failed" ELSE txn[c]]
    /\ pcR' = IF pay = "paid" \/ (RetryRechecksOrder /\ (HoldsCapture \/ Closed)) THEN "unlock" ELSE "create"
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, remote, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   lockHolder, pcW, pcC, snap, prevR, pcF, ghost>>

\* CreateKomercePayment::handle -> initiatePayment (30-40): Komerce opens
\* charge 2. No lock spans this call, so a charge opened for an order closed
\* meanwhile breaks NoChargeForClosedOrder even when the save below refuses
\* it: the charge exists at the provider (D-L6-04).
RetryCreatesCharge ==
    /\ pcR = "create"
    /\ remote' = [remote EXCEPT ![2] = "pending"]
    /\ ghost' = [ghost EXCEPT !.chargeForClosed = @ \/ Closed]
    /\ pcR' = "persist"
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   lockHolder, pcW, pcC, snap, prevR, pcF>>

\* CreateKomercePayment::handle (46-57), one transaction under the order row
\* lock: an order that holds a capture or was closed meanwhile is refused
\* (PaymentRetryRefused) and nothing is saved. Otherwise persistResult saves
\* the pending transaction and komerce.payment_ref; the customer is shown the
\* charge from here on.
RetryPersists ==
    /\ pcR = "persist"
    /\ IF RetryPersistRechecksOrder /\ (HoldsCapture \/ Closed)
          THEN UNCHANGED <<txn, ref, ghost>>
          ELSE /\ txn' = [txn EXCEPT ![2] = "pending"]
               /\ ref' = 2
               /\ ghost' = [ghost EXCEPT !.chargeForClosed = @ \/ Closed]
    /\ pcR' = "unlock"
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, remote, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   lockHolder, pcW, pcC, snap, prevR, pcF>>

RetryEnds ==
    /\ pcR = "unlock"
    /\ lockHolder' = IF lockHolder = "retry" THEN "none" ELSE lockHolder
    /\ pcR' = "done"
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   pcW, pcC, snap, prevR, pcF, ghost>>

-----------------------------------------------------------------------------
(* Staff record a refund: RecordOrderRefund::handle, one transaction under
   the order lock (lines 43-173). At most two: a partial one, then the rest. *)
\* Timing assumption, not code: a refund follows a person reading the paid
\* order, so unless StrictTiming it never lands between pay again's last
\* re-check (RetryMarksFailed) and Komerce opening the new charge, which is
\* one create call (D-L6-04, scripts/qa/l6/scenarios/L6-11). A refund after
\* that call is the save's to refuse (RetryPersists).
StaffRefunds(full) ==
    /\ StrictTiming \/ pcR # "create"
    /\ refunds < 2
    /\ pay \in {"paid", "partially_refunded"}
    /\ refunds' = refunds + 1
    /\ pay' = IF full THEN "refunded" ELSE "partially_refunded"
    /\ UNCHANGED <<ask, status, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals, lockHolder,
                   proofTxn, pcW, pcC, snap, pcR, prevR, pcF, pcP, ghost>>

(* Manual transfer: staff approve an uploaded proof, VerifyPaymentProof::approve
   -> MarkOrderPaid with driver "manual" and the proof's own reference. Only
   the MarkOrderPaid call is modeled; the proof row's own status is not. *)
ProofApprovalStarts(p) ==
    /\ ~Komerce
    /\ pcP[p] = "idle"
    \* The approval's unlocked pre-check: a cancelled or voided order is refused.
    /\ pcP' = [pcP EXCEPT ![p] = IF status = "cancelled" \/ pay = "voided" THEN "done" ELSE "lock"]
    /\ UNCHANGED <<ask, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals, lockHolder,
                   proofTxn, refunds, pcW, pcC, snap, pcR, prevR, pcF, ghost>>

ProofApprovalLock(p) ==
    LET v == MarkPaidVerdict(p) IN
    /\ pcP[p] = "lock"
    /\ IF v = "handled"
          THEN /\ pay' = "paid"
               /\ status' = IF status = "new" THEN "processing" ELSE status
               /\ proofTxn' = [proofTxn EXCEPT ![p] = "captured"]
               /\ paidEvents' = paidEvents + 1
               /\ ghost' = [ghost EXCEPT !.paidWhileClosed = @ \/ Closed,
                                         !.repaidAfterRefund = @ \/ pay \in {"partially_refunded", "refunded"}]
          ELSE UNCHANGED <<pay, status, proofTxn, paidEvents, ghost>>
    /\ pcP' = [pcP EXCEPT ![p] = "done"]
    /\ UNCHANGED <<ask, ref, remote, txn, disputes, acked, cancelEvents, stockReleases, discountHeld,
                   couponUse, couponReleases, parcel, withdrawals, lockHolder, refunds, pcW, pcC, snap, pcR, prevR, pcF>>

-----------------------------------------------------------------------------
(* A parcel withdrawn by its provider: OrderShipmentObserver ->
   ReturnWithdrawnParcelStock, its own transaction after the save commits. *)

\* A provider cancels a booked parcel while its order stays open (Biteship
\* "rejected" / "courier not found", a cancel in KiriminAja's dashboard): its
\* webhook or the tracking sync saves the parcel cancelled. Both find it by its
\* order number (external_reference), so never before that is saved.
ProviderWithdrawsOpenParcel ==
    /\ status # "cancelled" /\ parcel.extRef
    /\ parcel.booking \in {"stored", "picked"} /\ ~parcel.cancelled
    /\ parcel' = [parcel EXCEPT !.booking = "cancelled", !.cancelled = TRUE]
    /\ withdrawals' = Withdrawn(parcel')
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases,
                   lockHolder, pcW, pcC, snap, pcR, prevR, pcF, ghost>>

\* ReturnWithdrawnParcelStock::handle: under the order row lock, every parcel
\* of a cancelled order withdrawn before pickup gives its units back unless
\* the release markers (ReleaseOrderShipmentStock) say they went back already.
WithdrawnParcelReturnsStock ==
    /\ withdrawals > 0
    /\ withdrawals' = withdrawals - 1
    /\ stockReleases' = IF /\ (status = "cancelled" \/ ~WithdrawChecksCancelled)
                           /\ parcel.cancelled
                           /\ ~(WithdrawLocksOrder /\ stockReleases > 0)
                           THEN stockReleases + 1 ELSE stockReleases
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   discountHeld, couponUse, couponReleases, parcel,
                   lockHolder, pcW, pcC, snap, pcR, prevR, pcF, ghost>>

-----------------------------------------------------------------------------
(* Fulfilment: FulfillShipmentsOnOrderPaid -> DispatchShipmentFulfillment ->
   FulfillOrderShipment -> ShipmentFulfillment::run ->
   KomerceDeliveryFulfillment::execute. *)

\* ShipmentFulfillment::blockedReason on a fresh read.
Bookable ==
    /\ ~parcel.awb /\ ~parcel.cancelled
    /\ status # "cancelled" /\ pay \notin {"voided", "refunded"}

\* DispatchShipmentFulfillment::handle (canFulfill) and ShipmentFulfillment::run.
FulfilStarts ==
    /\ pcF = "idle"
    /\ paidEvents > 0
    /\ pcF' = IF pay = "paid" /\ Bookable THEN "storecheck" ELSE "done"
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   lockHolder, pcW, pcC, snap, pcR, prevR, ghost>>

\* assertEligible before Store Order (line 188).
FulfilStoreCheck ==
    /\ pcF = "storecheck"
    /\ pcF' = IF Bookable \/ ~FulfilRechecksOrder THEN "store" ELSE "done"
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   lockHolder, pcW, pcC, snap, pcR, prevR, ghost>>

\* Store Order (line 192): Komerce now holds a delivery order.
FulfilStores ==
    /\ pcF = "store"
    /\ parcel' = [parcel EXCEPT !.booking = "stored"]
    /\ pcF' = "storepersist"
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases,
                   lockHolder, withdrawals, pcW, pcC, snap, pcR, prevR, ghost>>

\* Lines 220-227: order_no saved (the shipment's external reference). On a
\* parcel the cancel closed meanwhile, OrderShipment::save opens it again.
FulfilStorePersists ==
    /\ pcF = "storepersist"
    /\ parcel' = [parcel EXCEPT !.extRef = TRUE, !.cancelled = @ /\ ~LandedBookingReopens]
    /\ pcF' = "pickupcheck"
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases,
                   lockHolder, withdrawals, pcW, pcC, snap, pcR, prevR, ghost>>

\* assertEligible before Request Pickup (line 254).
FulfilPickupCheck ==
    /\ pcF = "pickupcheck"
    /\ pcF' = IF Bookable \/ ~FulfilRechecksOrder THEN "pickup" ELSE "done"
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases, parcel, withdrawals,
                   lockHolder, pcW, pcC, snap, pcR, prevR, ghost>>

\* Request Pickup: the courier is booked unless Komerce cancelled the order.
FulfilPickup ==
    /\ pcF = "pickup"
    /\ IF parcel.booking = "stored"
          THEN /\ parcel' = [parcel EXCEPT !.booking = "picked"]
               /\ pcF' = "pickuppersist"
          ELSE /\ pcF' = "done"
               /\ UNCHANGED parcel
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases,
                   lockHolder, withdrawals, pcW, pcC, snap, pcR, prevR, ghost>>

\* AWB and status "labeled" saved, from the copy read before the pickup request.
FulfilPickupPersists ==
    /\ pcF = "pickuppersist"
    /\ parcel' = Labeled(parcel)
    /\ pcF' = "done"
    /\ UNCHANGED <<ask, proofTxn, refunds, pcP, status, pay, ref, remote, txn, disputes, acked, paidEvents, cancelEvents,
                   stockReleases, discountHeld, couponUse, couponReleases,
                   lockHolder, withdrawals, pcW, pcC, snap, pcR, prevR, ghost>>

-----------------------------------------------------------------------------

Settled ==
    /\ \A d \in Deliveries : pcW[d] \in {"idle", "done"}
    /\ \A p \in Proofs : pcP[p] \in {"idle", "done"}
    /\ \A a \in Cancellers : pcC[a] \in {"idle", "done"}
    /\ pcR \in {"idle", "done"}
    /\ pcF \in {"idle", "done"}
    /\ cancelEvents = 0
    /\ withdrawals = 0
    /\ ~ask.inFlight /\ ~ask.queued /\ ask.scan # "answered"

\* Nothing is running: a valid place to stop, not a deadlock.
Finished == Settled /\ UNCHANGED vars

Next ==
    \/ \E c \in Charges : CustomerPays(c) \/ ChargeExpires(c)
    \/ \E d \in Deliveries :
          \/ WebhookArrives(d) \/ WebhookRead(d) \/ WebhookRetrieve(d)
          \/ WebhookLock(d) \/ WebhookCheck(d) \/ WebhookWrite(d)
    \/ ExpiryStarts \/ StaffStarts \/ StaffCancelsPaid
    \/ \E a \in Cancellers :
          \/ CancelTakesLock(a) \/ CancelReconciles(a) \/ CancelReconcileLock(a)
          \/ CancelRefresh(a) \/ CancelLocal(a)
          \/ CancelFailsTxns(a) \/ CancelEnds(a)
    \/ OrderCancelledListeners \/ WithdrawalConfirmed \/ QueuedWithdrawal \/ StaffRepeatCancel
    \/ TrackingAnswers \/ TrackingPersists
    \/ ProviderWithdrawsOpenParcel \/ WithdrawnParcelReturnsStock
    \/ RetryStarts \/ RetryRetrievesPrev \/ RetryReconcileLock \/ RetryMarksFailed
    \/ RetryCreatesCharge \/ RetryPersists \/ RetryEnds
    \/ FulfilStarts \/ FulfilStoreCheck \/ FulfilStores \/ FulfilStorePersists
    \/ FulfilPickupCheck \/ FulfilPickup \/ FulfilPickupPersists
    \/ StaffRefunds(FALSE) \/ StaffRefunds(TRUE)
    \/ \E p \in Proofs : ProofApprovalStarts(p) \/ ProofApprovalLock(p)
    \/ Finished

Spec == Init /\ [][Next]_vars

-----------------------------------------------------------------------------
(* Rules. Each names the code that promises it. *)

\* MarkOrderPaid.php:28-29: OrderPaid fires once, so fulfilment, the invoice
\* number and the paid mail happen once.
OrderPaidFiresOnce == paidEvents <= 1

\* MarkOrderPaid.php:65-67, MarkOrderPaidFromKomerce.php:178: a cancelled or
\* voided order is never marked paid.
CancelledOrderNeverPaid == ~ghost.paidWhileClosed

\* CancelOrderWithProviders.php:108-111: an automatic expiry never cancels an
\* order that was paid meanwhile.
ExpiryNeverCancelsPaid == ~ghost.autoCancelledPaid

ExpiryOnlyWhileAwaitingPayment == ~ghost.expiryCancelledIneligible

\* MarkOrderPaidFromKomerce.php:75-108, 165-169, 182-199: money Komerce took
\* is either this order's capture or a payment_disputes row a human refunds.
EveryCaptureAccounted ==
    \A c \in acked : txn[c] = "captured" \/ c \in disputes

\* ResolveKomercePaymentInstructions.php:53-60 (canRetry): no new charge is
\* opened for, or shown on, a cancelled, voided or refunded order.
NoChargeForClosedOrder == ~ghost.chargeForClosed

\* RetryKomercePayment.php closePreviousCharges: a new charge is opened only
\* once every earlier one is closed at Komerce, so the customer never holds two.
OnePayableCharge == Cardinality({c \in Charges : remote[c] = "pending"}) <= 1

\* MarkOrderPaid.php (holdsCapture, isClosed): a partially or fully refunded
\* order is never marked paid again by a late capture or proof approval.
RefundedOrderNeverRepaid == ~ghost.repaidAfterRefund

\* ReleaseOrderShipmentStock.php:18-34: reserved stock goes back once.
StockReleasedOnce == stockReleases <= 1

\* CancelOrderWithProviders.php:34-37 + ShipmentFulfillment.php:33-37: once a
\* cancel has played out, the courier never collects goods of a cancelled
\* order, so released stock never also ships.
CancelledGoodsNeverShip == Settled => (parcel.booking = "picked" => status # "cancelled")

\* ReturnWithdrawnParcelStock + CancelOrderWithProviders::cancel: once a
\* cancel has played out, a cancelled order whose parcel no courier carries
\* (cancelled locally or withdrawn by its provider) has its stock back.
WithdrawnStockComesBack == (Settled /\ status = "cancelled" /\ parcel.cancelled) => stockReleases = 1

\* ReturnWithdrawnParcelStock: a parcel withdrawn while its order stays open
\* keeps its stock for the order (it may be booked again and ship).
StockBackOnlyWhenCancelled == stockReleases > 0 => status = "cancelled"

\* CancelShipmentsOnOrderCancelled + CancelShipmentBooking: once a cancel has
\* played out, Komerce holds no live booking of the cancelled order's parcel ...
NoBookingLeftBehind == (Settled /\ status = "cancelled") => parcel.booking \notin {"stored", "picked"}

\* ... it was asked to withdraw it once (it refuses a second request) ...
BookingWithdrawnOnce == ask.sent <= 1

\* ... and a parcel reads as cancelled when, and only when, Komerce holds nothing for it.
ParcelSaysWhoHoldsIt ==
    /\ (Settled /\ parcel.booking = "cancelled") => parcel.cancelled
    /\ parcel.cancelled => ~(parcel.extRef /\ parcel.booking \in {"stored", "picked"})

\* ReleaseDiscountOnOrderCancelled.php:15-29: an unpaid cancelled order gives
\* its coupon use back once; a paid order keeps it.
CouponReleasedOnce == couponReleases <= 1 /\ couponUse >= 0
PaidOrderKeepsCoupon == MoneyTaken => couponReleases = 0

TypeOK ==
    /\ status \in {"new", "processing", "cancelled"}
    /\ pay \in {"pending", "paid", "partially_refunded", "refunded", "voided"}
    /\ ref \in Charges
    /\ refunds \in 0..2
    /\ remote \in [Charges -> {"none", "pending", "paid", "cancelled", "expired"}]
    /\ txn \in [Charges -> {"none", "pending", "failed", "captured"}]
    /\ disputes \subseteq Charges /\ acked \subseteq Charges
    /\ lockHolder \in {"none", "retry"} \cup Cancellers
    /\ withdrawals \in 0..3
=============================================================================
