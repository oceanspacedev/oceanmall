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
