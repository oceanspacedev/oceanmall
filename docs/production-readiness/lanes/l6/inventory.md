# L6: financial and inventory integrity

Customer API, cpanel actions, provider webhooks and the scheduler all write the
same store. The evidence is from real application processes on a dedicated
PostgreSQL 17 database, with a deterministic provider on loopback. It is not
evidence of real Komerce callback delivery, QRISLY entitlement or cpanel UI.

| Boundary | Promise and implementation | Observable records |
|---|---|---|
| Customer submits checkout | `app/Actions/CreateOrder.php:73-88,669-679`: lock cart then take discount row lock before pricing adjustments; `vendor/shopper/cart/src/Actions/CreateOrderFromCartAction.php:122-155` reserves a coupon use. `app/Stock/AllocationPlanStockAllocator.php:26` checks the planned quantities under the stock reserver's lock. | HTTP result, order count, inventory movements per product/warehouse, held coupon and redemption |
| Duplicate or late payment | `app/Actions/Orders/MarkOrderPaid.php:58-122`: decide on locked row, match amount/reference, capture and fire `OrderPaid` only for the original transition. `app/Integrations/Komerce/Actions/Payment/MarkOrderPaidFromKomerce.php:71-89,133-145,176-204,218-245`: verify other references and record disputes; signed and QRISLY controllers decide whether to acknowledge. | Payment transaction type/amount, payment status, invoice, notice and disputes |
| Refund or manual transfer | `app/Actions/Cpanel/VerifyPaymentProof.php:22` calls the neutral paid action; `app/Actions/Orders/RecordOrderRefund.php:55-65,106-149` locks order, records refund transaction and linked refund. Proof-row decisions and finance UI belong to L2. | Capture, ordinary refund versus dispute refund, status, linked ledger entry |
| Expiry, cancel, retry | `app/Console/Commands/ExpireUnpaidOrders.php:75-122,143-163`, `app/Actions/Orders/RetryOrderPayment.php:32-69`, `app/Actions/Orders/CancelOrderWithProviders.php:73-85,128-166`: opening and closing a payment share a per-order cache lock; the DB recheck controls local stock release. `RetryKomercePayment.php:65-78` is **before**, not after, remote issuance. | Local status, provider charge state, coupon reuse and reversal, open replacement |
| Fulfilment and returns | `app/Shipping/ShipmentFulfillment.php:33`, `app/Actions/Stock/ReleaseOrderShipmentStock.php:19-43`, `app/Listeners/ReleaseDiscountOnOrderCancelled.php:22`, `app/Actions/Cpanel/ProcessReturnRequest.php:64-75`: fulfil only an eligible order; release a reservation once and lock the return before restocking. | Shipment status, AWB, release marker, inventory and coupon history |
| Reconciliation | `scripts/qa/reconcile.php` derives totals from quantity, price, line discount and shipping; compares captured amount, successful refund ledger links, stock history, paid/COD shipment state and coupon holds. PostgreSQL uses one read-only repeatable-read snapshot. | One line per violation and nonzero exit; `--order=...` never silently passes for an absent order |

The default reconciliation scope is metadata-bearing orders plus global
coupon/stock checks, not every seeded demo row. `--all` includes demo rows;
`--order` still runs global stock/coupon checks. Payments outside the store,
bank settlements, and amounts actually received by a courier cannot be
certified by querying this database. Stock is the sum of movement rows, not a
second independent counter. A provider status cache and a finite cache-lock
lease are not equivalent to database serialization.
