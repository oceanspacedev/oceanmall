// View for the pstack /statechart skill: what an operator sees of one order.
const payable = (v) => Object.values(v.remote ?? {}).includes("pending");

const order = (v) => {
  if (v.pay === "refunded") {
return v.status === "cancelled" ? "Cancelled and refunded" : "Fully refunded";
}

  if (v.pay === "partially_refunded") {
return v.status === "cancelled" ? "Cancelled after partial refund" : "Partially refunded";
}

  if (v.status === "cancelled") {
return v.pay === "paid" ? "Cancelled after payment" : "Cancelled, payment voided";
}

  return v.pay === "paid" ? "Paid" : "Awaiting payment";
};

export const title = "One OceanMall order paid through Komerce";

export const state = (v) => order(v) + (payable(v) ? ", a charge is payable" : "");

export const group = (v) => (v.status === "cancelled" ? "closed" : "open");

export const colors = { open: "blue", closed: "tan" };

const labels = {
  CustomerPays: "the customer pays at Komerce",
  ChargeExpires: "the VA / QR expires",
  WebhookArrives: "Komerce calls back: paid",
  WebhookRead: "the callback reads the order",
  WebhookRetrieve: "the callback reads the payment back",
  WebhookLock: "the callback locks the order and decides",
  WebhookCheck: "the callback checks the order (no lock)",
  WebhookWrite: "the callback marks the order paid (no lock)",
  ExpiryStarts: "the expiry job picks the order",
  StaffStarts: "staff or the customer press cancel",
  StaffCancelsPaid: "staff cancel the paid order",
  StaffRefunds: "staff record a refund",
  CancelTakesLock: "the cancel takes the payment lock",
  CancelReconciles: "the cancel asks Komerce about the payment",
  CancelReconcileLock: "the cancel finds the payment and settles the order",
  CancelRefresh: "the cancel re-reads the order",
  CancelLocal: "the order is cancelled and its stock released",
  CancelFailsTxns: "the cancel marks pending payments failed",
  CancelEnds: "the cancel ends",
  OrderCancelledListeners: "the cancel listeners run",
  WithdrawalConfirmed: "Komerce confirms the withdrawal",
  QueuedWithdrawal: "the queue withdraws the booking",
  TrackingAnswers: "Komerce answers a tracking sync",
  TrackingPersists: "the sync saves that answer",
  StaffRepeatCancel: "staff press cancel again",
  ProviderWithdrawsOpenParcel: "the provider cancels the parcel of an open order",
  WithdrawnParcelReturnsStock: "a withdrawn parcel's stock goes back",
  RetryStarts: "the customer presses pay again",
  RetryRetrievesPrev: "pay again reads the old charge",
  RetryReconcileLock: "pay again finds the payment and settles the order",
  RetryMarksFailed: "pay again re-reads the order",
  RetryCreatesCharge: "pay again opens a new charge",
  RetryPersists: "pay again shows the new charge",
  RetryEnds: "pay again ends",
  FulfilStarts: "fulfilment starts",
  FulfilStoreCheck: "fulfilment checks the order",
  FulfilStores: "Komerce stores the delivery",
  FulfilStorePersists: "fulfilment saves the delivery",
  FulfilPickupCheck: "fulfilment checks again",
  FulfilPickup: "the courier pickup is booked",
  FulfilPickupPersists: "the parcel is labelled",
  Finished: null,
};

export const step = (action) => labels[action] ?? action;
