# L2 review round 2 fixes (2026-12-11)

Closes the two findings `reviews/l2l3-r2.md` left on L2 at `d0be5e3`.

## D-L2-012: a cancelled order booked its cost of goods (`5355de9`)

- Cause: `7aeddd9` kept cancelled paid orders in the reports so their sale and refund show. It also kept their COGS, although cancelling restocks. Paid 111000, unit cost 60000, cancelled before dispatch, fully refunded: cogs 60000, gross_profit -60000.
- Fix: `FinanceReportService::costOfGoods()` is the one rule, 0 for a cancelled order and the item cost snapshot otherwise. The margin report (and the dashboard cards and revenue chart built on it), promo ROI and the cpanel order summary card all call it.
- Round-1 guarantees kept: the cancelled sale and its refund stay in the reports, and a refund counts once (`test_staff_cancelled_then_refunded_paid_order_stays_in_reports`, `test_refund_ticket_awaiting_processing_is_not_counted_as_refunded` still pass).
- Test: `Fase3GovernanceFinanceTest::test_cancelled_order_books_no_cost_of_goods_because_cancelling_restocks`, one cancelled and one open order with the same cost. Reverting the whole fix fails it with cogs 120000 instead of 60000. Reverting only promo ROI fails it with net_margin -9000 instead of 51000. Reverting only the order card fails it with cogsTotal 60000 instead of 0.
- Known limit: a staff cancel after goods left the warehouse does not restock (`CancelOrderWithProviders`). Such an order now books no COGS either. That matches the reviewer's rule and is an operator question if those orders matter.

## D-L2-013: refunded open order, proof refused as "cancelled" (`b56ffbf`)

- Cause: `MarkOrderPaid` answers `cancelled_order` for every closed order, a full refund included. `VerifyPaymentProof` mapped that answer only to "Pesanan sudah dibatalkan...".
- Fix: `VerifyPaymentProof` refuses a fully refunded order that is not cancelled itself, with "Pembayaran pesanan sudah dikembalikan penuh sehingga bukti bayar tidak dapat disetujui." A cancelled order keeps the cancelled message. Messages in this action are plain Indonesian strings, not translation keys.
- Test: `Fase2RefundRmaAndProofTest::test_a_pending_proof_on_a_fully_refunded_open_order_is_refused_as_refunded_not_cancelled`. Without the fix it fails with: `Failed asserting that 'Pesanan sudah dibatalkan sehingga bukti bayar tidak dapat disetujui.' contains "dikembalikan penuh"`.

## Not changed (operator decisions or one-off data tasks)

The settlement export shows no refunds. A refund is reported in the sale's period. Other pending proofs on a paid or refunded order stay pending. Existing cancelled-but-shipped rows (orders 57 and 58 and the like) need a one-off `SyncOrderShippingFromShipments`.

## Verification

Run from `qa/l2-cod-finance` with `php -d memory_limit=1G vendor/bin/phpunit` (no `SHIPPING_COMBINE_ZONE_OPTIONS` override needed).

- SQLite, at `b56ffbf`: 1451/1451 passed, 10633 assertions (1449 before plus the 2 new tests).
- PostgreSQL 17.12 (`oceanmall-qa-pg`, database `l2_fix_phpunit`), `DB_CONNECTION=pgsql` with `DB_*` in the process environment:
  - Run 1 at `b56ffbf`: 1435 passed, 15 failed, 1 skipped. 14 are the PostgreSQL-only failures that also fail at base `d0be5e3` when run alone (JSON path on TEXT `notifications.data`, a 32-character `sh_orders.number`, and similar), fixed in another lane. The 15th, `Iteration11AdversarialRemediationTest::test_bug_2_...` (`66` vs `67`, a shipment binding picked without a stable order), passes alone at base and three times alone at `b56ffbf`.
  - Run 2 at `b56ffbf`: 1436 passed, the same 14 failed, 1 skipped. `test_bug_2` passed. It is an order-dependent flake outside finance and proofs, not a failure these commits add.
  - Both new tests pass on PostgreSQL.

## D-L2-012 follow-up: a cancelled order that shipped books its cost of goods (`8aac2f9`, `8b5716c`, `07c9724`)

Closes Grok 4.7's review of `5355de9`. It replaces the "Known limit" bullet above.

- Cause: `5355de9` booked 0 COGS for every cancelled order. `CancelOrderWithProviders` gives back only the parcels that have not shipped, so an order cancelled in transit kept its goods out of stock. Reviewer probe: one unit shipped (stock 10 → 9, AWB set), staff cancel, full refund 111000. Stock stays 9 and COGS was 0, expected 60000.
- Rule: a cancelled order books the cost of the shipment lines its cancel did not give back to stock. The record is the one the cancel already writes on the order through `ReleaseOrderShipmentStock`: `metadata.stock_released_at` (whole order, also the legacy `komerce.` key) or `metadata.released_shipment_ids`. `ReleaseOrderShipmentStock::unreleasedShipments()` reads it and skips an origin superseded by its reship, because the replacement carries the same goods. `FinanceReportService::costOfGoods()` prices those lines with each item's `unit_cost_amount`. An open order keeps the full item cost.
- Why the record and not `hasShipped()` at report time: `CancelShipmentsOnOrderCancelled` asks the courier to cancel a booked parcel after the order cancel, and that can turn it `cancelled`. A report-time `hasShipped()` would then answer "not shipped" and book 0, although no stock came back. The record does not change afterwards. It also costs no per-order queries.
- Split order: one parcel shipped, one put back, books only the shipped parcel's lines (60000 of 85000 in the test).
- Order without any shipment row: books 0, as before. Checkout always writes shipment rows and `EnsureOrderShipments` adds them for legacy orders, and a cancel releases nothing without them.
- Queries: the margin report and promo ROI load the cancelled orders' shipments and lines in 2 queries per report. Measured with 200 paid orders, 100 of them cancelled with a parcel each: `profitAndMargin` and `promoRoi` each go from 4 to 6 queries. The cpanel order summary card runs those 2 queries only for a cancelled order.
- Tests in `Fase3GovernanceFinanceTest`:
  - `test_cancelled_order_books_cost_of_goods_that_shipped_and_were_not_restocked`: shipped then cancelled, then the courier cancels the parcel. COGS stays 60000 in the margin report, promo ROI and the order card.
  - `test_cancelled_split_order_books_only_the_parcel_that_shipped`.
  - `test_cancelled_order_whose_parcel_never_shipped_books_no_cost_of_goods`: stock goes back to 10 and COGS is 0.
  - At `8aac2f9` (tests only) the first two fail with `Failed asserting that 0 is identical to 60000.` The third passes before and after the fix. `test_cancelled_order_books_no_cost_of_goods_because_cancelling_restocks` still passes unchanged.
- `07c9724`: `EnsureOrderShipments` read an order's shipments with no `ORDER BY`. On PostgreSQL the heap order of `order_shipments` shifts with unrelated reads, so `CodCompatibilityAndPaymentFilterTest::test_split_shipment_cod_order_renders_cpanel_and_prorates_order_level_discount_without_over_collecting` failed in both full PostgreSQL runs at `8b5716c` (`cod_value` `[56667, 93333]`). It passed in a control run at base `e1816df` and alone. Reading in id order makes it pass in the full run.

### Verification

- SQLite at `07c9724`: 1454/1454 passed, 10666 assertions (1451 before plus the 3 new tests).
- PostgreSQL 17 (`oceanmall-qa-pg`, `l2_fix_phpunit`), full suite:
  - Base `e1816df` control: 1435 passed, the 14 known PostgreSQL-only failures plus `test_bug_2`.
  - `8b5716c`, two runs: 1437 passed, the 14 known, `test_bug_2`, and the COD split test above.
  - `07c9724` content: 1439 passed, only the 14 known failures, 1 skipped. `test_bug_2` passed in this run.

## D-L2-012 round 5: a cancelled order's cost of goods comes from the stock ledger (`9a10d56`, `e6538fc`)

Closes Grok 4.7's review of `8b5716c`. It replaces the "Order without any shipment row" bullet above.

### The premise, tested

Rounds 3 and 4 both worked out "what came back into stock" from the order's parcels and the cancel's release markers. Each missed a path that moves stock without touching those records. Stock in Shopper is not a column: it is the sum of `sh_inventory_histories.quantity`, and every row has a `reference` morph. The question was whether every path that moves stock for an order writes a row that references the order.

| Path | Writer | Row | References the order |
|---|---|---|---|
| Checkout reservation, web and API (`CreateOrder` → Shopper `CreateOrderFromCartAction`) | `Shopper\Core\Stock\LockingStockReserver::applyAllocations` (vendor, line 69) | -qty per warehouse | yes |
| Cancel release, for every cancel: cpanel cancel and archive, customer cancel, `orders:expire-unpaid`, Komerce / Midtrans / Xendit / Stripe expiry, all through `CancelOrderWithProviders` | `ReleaseOrderShipmentStock::releaseLine` (`:162`) | +qty | yes |
| Return restock | `ProcessReturnRequest::restock` (`:94`) | +qty | yes |
| Allocation override | `OverrideAllocation::transferStock` (`:367`, `:377`) | +qty at the source, -qty at the destination | yes, net 0 |
| Staff stock edit (product and variant inventory screens) | Livewire `Inventory`, `VariantStock` | +/- | no order involved |
| Reship, fulfilment, courier cancel, tracking | none | none | not applicable |
| Shopper `RestoreOrderStockListener` | not registered in this app | none | not applicable |

Every release writer since the first one (`5ad4642`, 2026-08-04) passes the order, so release rows already in the database are counted too. The real checkout test (`test_cogs_snapshot_invoice_numbering_pkp_invoice_and_finance_exports`) now asserts that the reservation row references the order.

### Rule chosen

The ledger is complete for orders, so one rule covers every case. A cancelled order books, per item, `min(quantity, max(0, units its own ledger rows still hold out of stock for that product))` times `unit_cost_amount`. Lines of the same product share those units: each unit is booked once across the order's lines (review of round 5 by Grok 4.7 found two lines each taking the whole pool; fixed with `test_two_lines_of_one_product_share_the_units_still_out`). An open order keeps the full item cost.

The reviewer's smaller change was to keep the parcel rule and add two cases: no parcel rows and no whole-order marker means not released, and restocked return quantities are subtracted per product. That is two more special cases and one more query. The next path that moves stock for an order would need a third. The ledger is the stock figure itself, so "units that did not come back into stock" is its sum by definition, and it needs one query. The parcel rule (`ReleaseOrderShipmentStock::unreleasedShipments()`) is deleted.

Limits:
- The floor at 0 per product means a product given back more often than it was taken (a double restock, which would be a stock defect) never lowers another item's cost.
- The cap at the item quantity keeps the cost of an item at or below what was sold.
- A product that does not track inventory (Shopper types other than standard and variant) has no reservation row and books 0 once cancelled.

### Root cause of the two cases

1. Order without `order_shipments` rows. `CancelOrderWithProviders` (`app/Actions/Orders/CancelOrderWithProviders.php:132-141`) releases stock only through parcels. With none, it releases nothing and the unit stays out, while the parcel rule summed an empty list and booked 0.
2. Return restocked by staff, then the order cancelled. `ProcessReturnRequest::restock()` writes a ledger row and `restocked_at` but changes no parcel or release marker, so the parcel rule still booked the full cost. This is reachable: the restock sets `shipping_status` to Returned or PartiallyReturned, which hides the cancel action, but the next `SyncOrderShippingFromShipments` (courier webhook or tracking refresh) derives it from the parcels again and the order can be cancelled.

### Change

- `app/Support/FinanceReportService.php:285` `costOfGoods(Order $order, ?array $unitsOut = null)` prices a cancelled order from the ledger. `:304` `unitsOutOfCancelled()` reads it for every cancelled order of a report in one grouped query (`reference_id`, `stockable_type`, `stockable_id`, `SUM(quantity)`; portable SQL).
- `app/Actions/Stock/ReleaseOrderShipmentStock.php`: `unreleasedShipments()` removed, it has no caller left.
- `OrderSummary` is unchanged and still calls `costOfGoods($order)`.

### Tests (`Fase3GovernanceFinanceTest`)

- `test_cancelled_order_without_parcel_rows_books_the_stock_its_cancel_kept_out`: no parcel rows, cancel, full refund. Stock stays 9 of 10, COGS 60000.
- `test_cancelled_order_books_no_cost_for_a_returned_unit_staff_restocked`: two units shipped, order completed by the customer, one unit returned (`SubmitReturnRequest`, approve, `restock`), shipping status synced from the parcel, cancel, full refund. Stock 9 of 10, COGS 60000.
- `test_finance_reports_run_the_same_queries_for_more_cancelled_orders`: the margin report and promo ROI run the same number of queries with 2 and with 8 cancelled orders.
- The helper `sellFromWarehouse()` now reserves with the order as reference, as `LockingStockReserver` does at checkout. Without that, the round 4 tests stand on stock rows checkout never writes.
- At `9a10d56` (tests on the `364c1c5` code) the first two fail and everything else passes:
  - `test_cancelled_order_without_parcel_rows_books_the_stock_its_cancel_kept_out`: `Failed asserting that 0 is identical to 60000.`
  - `test_cancelled_order_books_no_cost_for_a_returned_unit_staff_restocked`: `Failed asserting that 120000 is identical to 60000.`
- At `e6538fc` all 14 tests of the file pass on SQLite and on PostgreSQL. Round 3 and 4 tests are unchanged apart from the helper: open orders keep their cost, the refund counts once, the cancelled sale stays in the reports.

### Queries

Measured with a throwaway probe (200 paid orders with one parcel each, 100 of them cancelled, 50 of those shipped):

| | `364c1c5` | `e6538fc` |
|---|---|---|
| `profitAndMargin` | 7 queries | 6 queries |
| `promoRoi` | 7 queries | 6 queries |
| COGS in the margin report | 9,000,000 | 9,000,000 |
| order card, `costOfGoods()` of a cancelled order | 2 queries | 1 query |

### Verification

Run from `qa/l2-cod-finance` at `e6538fc` with `php -d memory_limit=1G vendor/bin/phpunit`.

- SQLite: 1457/1457 passed, 10688 assertions (1454 before plus the 3 new tests).
- PostgreSQL 17 (`oceanmall-qa-pg`, `l2_fix_phpunit`, `DB_CONNECTION=pgsql` with `DB_*` in the process environment): 1441 passed, 15 not passing, 1 skipped. 14 are the PostgreSQL-only failures of `docs/production-readiness/evidence/baseline/phpunit-postgresql.txt`, the same names. The 15th is the known order-dependent flake `Iteration11AdversarialRemediationTest::test_bug_2_...` (`66` vs `67`), which passed 3 times of 3 alone at this head. `Fase3GovernanceFinanceTest` passes 14/14 on PostgreSQL.

### D-L2-014: cancelling an order without parcel rows never restocks (open, owner)

A paid order with no `order_shipments` rows that nothing shipped stays out of stock when it is cancelled: `CancelOrderWithProviders` only releases through parcels, and `hasShipped()` answers false. The new test shows stock 9 of 10 after the cancel. Storefront checkout always writes parcel rows (`CreateOrder` refuses a plan that does not list every cart product), so this hits orders placed before parcels existed or by another Shopper flow, the ones `EnsureOrderShipments` fills at fulfilment. Not fixed here: it changes stock allocation, which AGENTS.md sends to an independent review, and the two candidate fixes differ. Releasing from the order's own reservation rows puts each unit back where it was taken (what Shopper's unregistered `RestoreOrderStockListener` does). Calling `EnsureOrderShipments` before the release books the default warehouse, which may not be where checkout took the stock. Once fixed, the finance rule needs no change: the test's stock goes back to 10 and its COGS to 0, and the test must be updated to say so. A count of such orders in production: open orders with no row in `order_shipments`.

### Open question for the owner

An open order whose return staff restocked still books the full item cost (the brief keeps open orders' COGS). Whether a restocked return should lower the cost of an order that stays open (Completed, refunded in part) is an accounting choice.
