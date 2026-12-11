# Lane L1 inventory: the prepaid order lifecycle

Scope: an order the customer pays before it ships (Komerce Payment VA or QRIS), from store setup
to delivery, review and finance. Line numbers are at the lane's starting commit plus its fixes.

## Roles

| Role | Where | What L1 exercises |
|---|---|---|
| Customer | storefront (Inertia/Vue), `/account/*` | register, verify mail, search, cart, coupon, checkout, pay, cancel, pay again, track, confirm receipt, review |
| Admin / warehouse | `/cpanel` (Shopper, Livewire) | warehouse pin point, order detail, label, packing slip, shipments, review approval |
| Finance | `/cpanel/reports/finance` + CSV export | margin, PPN, promo, settlement rows of paid orders |
| Komerce | Payment API, Delivery API (sandbox) | VA/QRIS create and status; tariff, Store Order, pickup, label, track, detail |
| Schedule / queue | `routes/console.php` | `orders:expire-unpaid` (15 min), `shipping:fulfill-paid` (5 min), `shipping:refresh-tracking` (hourly), `shipping:sync-carriers` (00:15) |

## Flow and where it lives

1. **Store setup.** Warehouse pin point and origin id: `App\Livewire\Shopper\InventoryForm` (cpanel
   Settings › Locations). Carriers: `shipping:sync-carriers` → `KomerceCarrierSync` enables the couriers
   Komerce Delivery offers on the warehouse route. Payment methods: `sh_payment_methods` rows with
   `driver=komerce`, `metadata.channel_code` = catalogue `bank_code`.
2. **Cart and coupon.** `Shop\CartController`, `Shop\CartCouponController::store` (Shopper `CartManager`).
   Prices include PPN 11% (`Pajak (termasuk PPN)` is informative).
3. **Checkout.** `Shop\CheckoutController`: `saveShippingAddress` (:334) voids the quote; `index` (:79)
   computes the allocation plan and quotes every package (`resolveAllocationAndRates`); `saveShippingOption`
   (:399) re-quotes and stores the picked rate; `placeOrder` (:631) refuses a method out of its amount range,
   then `CreateOrder::handle` (:48) and `InitiateOrderPayment`.
   - The session is JSON (`config/session.php`): objects come back as arrays. `CheckoutSession::allocationPlan()`
     rebuilds the plan (D-L1-002).
   - `CreateOrder` refuses an order whose plan no longer matches the cart (:90) or a package without a rate (:100),
     reserves stock (Shopper `LockingStockReserver` + `AllocationPlanStockAllocator`) and the coupon use
     (`DiscountRedemption`).
4. **Payment.** `KomerceDriver::createViaPaymentApi` (:491) → `POST /api/v1/user/payment/create`. The
   instructions (VA number, QR string, expiry) are stored in `orders.metadata.komerce` and the `initiate`
   transaction. VA expiry 24 h, sandbox QRIS 5 min (`paymentExpiresAt` :199).
5. **Paid.** Webhook `webhooks/komerce/payment` (signature HMAC-SHA256 of the raw body,
   `KomerceDriver::handleWebhook` :425) or `komerce:simulate-payment` → `MarkOrderPaidFromKomerce::handle`
   (:45): always re-reads the status from Komerce, idempotent for a paid order, raises a dispute for money on a
   cancelled order, then `MarkOrderPaid` (:50) fires Shopper `OrderPaid`.
   Listeners (`AppServiceProvider` :219-221): `RecordOrderPaidFinancials` (paid_at, invoice number, net
   settlement), `SendOrderPaidNotification`, `FulfillShipmentsOnOrderPaid` → `DispatchShipmentFulfillment` (:32).
6. **Fulfilment.** `FulfillOrderShipment` job → `KomerceDeliveryFulfillment`: Store Order
   (`storeOrderPayload` :310, grand_total = lines + shipping since D-L1-003), pickup, AWB, label (base64 kept
   in shipment metadata). Failures land in `metadata.komerce.fulfillment_error`; `shipping:fulfill-paid` retries.
7. **Tracking and delivery.** Customer `Account\TrackShipmentController` → `RefreshShipmentTracking::handleForCustomer`;
   webhook `webhooks/komerce/delivery` (no signature, refresh signal only: `ApplyDeliveryWebhookStatus`).
   Cpanel courier simulator (`KomerceOrderShipping::simulate*`, local and testing only, :507). Delivered →
   order `completed` and the "Pesanan sampai" mail.
8. **Customer closes.** `ConfirmOrderReceived::handle` (:24, every non-cancelled parcel shipped) and the
   product review (`Shop\ProductReviewController`, approved by staff in `/cpanel/reviews`).
9. **Finance.** `FinanceReportService`: margin, `ppnReport` (:104), `promoRoi` (:142), `settlementAndCod` (:196).
10. **Unpaid recovery.** `orders:expire-unpaid` (`ExpireUnpaidOrders::handle` :51) and customer cancel
    (`CancelCustomerOrder::handle` :42, unpaid only) both go through `CancelUnpaidKomerceOrder`: re-check the
    status, try the remote cancel, cancel locally; `ReleaseDiscountOnOrderCancelled` (:33) gives the coupon back,
    Shopper releases stock. Pay again: `RetryOrderPayment` → `RetryKomercePayment`, same method only.

## Business rules that matter here

- Money is integer IDR everywhere (patched Shopper currency, `patches/shopper-core-idr-zero-decimal.patch`).
- Order total = goods − coupon + shipping; tax is included in prices and shown, never added.
- A paid order is never cancelled by the customer; staff cancel and record the refund (`RecordOrderRefund`).
- Komerce is never trusted from a callback body: every PAID is re-read from the status API.
- No change of payment method on an unpaid order (web or API): pay again uses the order's method.
- Customer self-cancel only while unpaid and unfulfilled (`CancelCustomerOrder::canCancel`).
- A delivered parcel completes the order; the customer can also confirm while it is shipped.
