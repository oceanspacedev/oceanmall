"""Turn a TLC counterexample of OrderPaymentRaces into numbered steps in the code's words."""

from __future__ import annotations

import re

ACTIONS = {
    "CustomerPays": "the customer pays charge {c} at Komerce",
    "ChargeExpires": "charge {c} passes its expiry_date at Komerce",
    "WebhookArrives": "Komerce delivers the paid callback of charge {c}",
    "WebhookRead": "MarkOrderPaidFromKomerce reads the order for charge {c} (no lock)",
    "WebhookRetrieve": "it reads charge {c}'s status back from Komerce",
    "WebhookLock": "MarkOrderPaid locks the order for charge {c} and decides",
    "WebhookCheck": "MarkOrderPaid (without a lock) checks the order for charge {c}",
    "WebhookWrite": "MarkOrderPaid (without a lock) marks the order paid with charge {c}",
    "ExpiryStarts": "orders:expire-unpaid reads the order list (the order's charge has expired)",
    "StaffStarts": "staff or the customer press cancel (CancelOrderWithProviders reads the order)",
    "StaffCancelsPaid": "CancelOrderWithProviders cancels the paid order under the row lock",
    "StaffRefunds": "staff record a refund under the order lock",
    "CancelTakesLock": "{a}: takes OrderPaymentLock and re-reads the order",
    "CancelReconciles": "{a}: CancelUnpaidKomerceOrder asks Komerce for the status of charge {snap}",
    "CancelReconcileLock": "{a}: its reconcile runs MarkOrderPaid for charge {snap}",
    "CancelRefresh": "{a}: refreshes the order (still unpaid and open)",
    "CancelLocal": "{a}: CancelOrderWithProviders cancels the order under the row lock",
    "CancelFailsTxns": "{a}: marks the order's pending Komerce transactions failed",
    "CancelEnds": "{a}: done",
    "OrderCancelledListeners": "the OrderCancelled listeners run (coupon release, provider shipment cancel)",
    "WithdrawalConfirmed": "Komerce confirms the cancel request; the parcel is saved cancelled",
    "QueuedWithdrawal": "CancelShipmentBooking finds the parcel free, reads it again and asks Komerce (or finds nothing to withdraw)",
    "TrackingAnswers": "Komerce answers a tracking sync: labeled",
    "TrackingPersists": "the tracking sync saves that answer on the parcel",
    "StaffRepeatCancel": "staff press cancel again on the cancelled order (OrderCancelled fires again)",
    "ProviderWithdrawsOpenParcel": "the provider cancels the booked parcel while the order is open (webhook / tracking saves it cancelled)",
    "WithdrawnParcelReturnsStock": "ReturnWithdrawnParcelStock locks the order and gives the withdrawn parcel's units back (or finds nothing to do)",
    "RetryStarts": "the customer presses \"pay again\": RetryOrderPayment finds the order open",
    "RetryRetrievesPrev": "the retry reads charge {prev} back from Komerce",
    "RetryReconcileLock": "the retry's reconcile runs MarkOrderPaid for charge {prev}",
    "RetryMarksFailed": "the retry marks pending transactions failed and refreshes the order",
    "RetryCreatesCharge": "the retry opens charge 2 at Komerce",
    "RetryPersists": "the retry saves charge 2 as the order's payment and shows it to the customer",
    "RetryEnds": "the retry is done",
    "FulfilStarts": "OrderPaid dispatches fulfilment of the paid order",
    "FulfilStoreCheck": "fulfilment checks the order is still bookable (assertEligible)",
    "FulfilStores": "Komerce Delivery stores the delivery order",
    "FulfilStorePersists": "fulfilment saves the delivery order number",
    "FulfilPickupCheck": "fulfilment checks again before the pickup request",
    "FulfilPickup": "Komerce books the courier pickup",
    "FulfilPickupPersists": "fulfilment saves the AWB and labels the parcel, unless it was cancelled meanwhile",
}

SHOWN = ["status", "pay", "ref", "remote", "txn", "disputes", "acked", "paidEvents",
         "stockReleases", "couponReleases", "parcel", "ask", "withdrawals"]


def _vars(block: str) -> dict[str, str]:
    found = {}
    for m in re.finditer(r"^/\\ (\w+) = (.*?)(?=\n/\\ |\n\n|\Z)", block, re.S | re.M):
        found[m.group(1)] = " ".join(m.group(2).split())
    return found


def _changed_key(before: str, after: str) -> str | None:
    """The first key whose value differs between two TLC function values."""
    pairs = lambda text: dict(re.findall(r"(<<\d+, \d+>>|\w+) (?::>|\|->) (\"?\w+\"?)", text))  # noqa: E731
    a, b = pairs(before or ""), pairs(after or "")
    for key in b:
        if a.get(key) != b[key]:
            return key
    seq_a, seq_b = re.findall(r'"(\w+)"', before or ""), re.findall(r'"(\w+)"', after or "")
    for i, (x, y) in enumerate(zip(seq_a, seq_b), 1):
        if x != y:
            return str(i)
    return None


def explain(output: str) -> list[str]:
    violated = re.search(r"Invariant (\w+) is violated", output)
    blocks = re.split(r"\nState \d+: ", output)[1:]
    lines = []
    prev: dict[str, str] = {}
    for number, block in enumerate(blocks, 1):
        head, _, body = block.partition("\n")
        action = re.match(r"<(\w+)", head)
        name = action.group(1) if action else "Initial"
        cur = _vars(body)
        if name == "Initial predicate" or number == 1:
            prev = cur
            continue
        c = _changed_key(prev.get("remote", ""), cur.get("remote", ""))
        delivery = _changed_key(prev.get("pcW", ""), cur.get("pcW", ""))
        if delivery and delivery.startswith("<<"):
            c = delivery[2]
        actor = _changed_key(prev.get("pcC", ""), cur.get("pcC", "")) or "?"
        snap = re.search(actor + r' \|-> (\d)', cur.get("snap", "")) if actor != "?" else None
        prev_charge = cur.get("prevR", "?")
        text = ACTIONS.get(name, name).format(
            c=c or "?", a={"expiry": "orders:expire-unpaid", "staff": "the cancel"}.get(actor.strip('"'), actor),
            snap=snap.group(1) if snap else "?", prev=prev_charge,
        )
        if name == "RetryPersists" and prev.get("ref") == cur.get("ref"):
            text = "the retry locks the order, finds it paid or closed and refuses to save charge 2 (PaymentRetryRefused)"
        changes = [f"{k}={cur[k]}" for k in SHOWN if k in cur and prev.get(k) != cur[k]]
        lines.append(f"{number - 1}. {text}" + (f"   [{'; '.join(changes)}]" if changes else ""))
        prev = cur
    if violated:
        lines.append(f"=> {violated.group(1)} no longer holds")
    return lines
