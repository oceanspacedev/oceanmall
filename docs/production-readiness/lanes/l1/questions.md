# Lane L1 open questions

## Q-L1-1 Is shipping part of the PPN base? (D-L1-004)

- **Today.** The cart tax engine taxes goods only: order ORD-20261211-000052 stores `tax_amount` 36.210
  (365.400 goods after OCEAN10 × 11/111), and the storefront, the customer invoice and the cpanel order
  show 36.210. `FinanceReportService::ppnReport` treats the whole `price_amount` (goods + 11.000 shipping)
  as tax-inclusive and reports PPN 37.301 and DPP 339.099 for the same order.
- **Why unclear.** Whether a shipping charge passed to the customer is a taxable delivery of the store or a
  reimbursement is a tax decision for the owner and the accountant.
- **Options.** (a) Shipping is not taxed: the PPN report uses the order's `tax_amount` and excludes
  shipping from DPP. (b) Shipping is taxed: the tax engine adds shipping to the taxable base, so the order,
  invoice and storefront show the higher PPN. Either way both figures must be the same number.

## Q-L1-2 Should a customer be able to change the payment method of an unpaid order?

- **Today.** No. Web and API "pay again" (`RetryOrderPayment`) reuse the order's method. A customer who
  picked a bank they cannot use must cancel (stock and coupon come back, L1-019) and order again.
- **Why unclear.** The brief lists "change of method", but no code or document defines it.
- **Options.** (a) Keep cancel-and-reorder. (b) Add a method switch on the unpaid order page, which has to
  close the previous charge first; Komerce documents no cancel endpoint (D-L1-005), so the old VA would stay
  payable until its own expiry.

## Q-L1-3 Komerce Payment cancel (D-L1-005)

- **Today.** `PaymentClient::cancel` posts to `/api/v1/user/payment/cancel`. On 2026-12-11 the sandbox
  answers 404 "404 page not found" to it and to every variant tried
  (`evidence/L1-019-va-cancel-probe.txt`), and the published endpoint list has no cancel at all
  (methods, create, status). The October notes say a VA cancel used to work once.
- **Effect.** A cancelled or expired order leaves its VA payable at Komerce until the VA's own expiry
  (24 h); a payment that still arrives is caught as `paid_after_cancellation` and needs a manual refund.
  Pay again is refused while the previous charge is still PENDING at Komerce.
- **Options.** Ask Komerce whether a cancel exists for production; otherwise drop the call, tell the
  customer on the cancelled order that the old VA must not be paid, and keep the dispute alert.
