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
