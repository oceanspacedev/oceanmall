# Review: 140a58c staff decision notices (qa/w4-notify)

Head `140a58ccc0990692329ee5297bc611eac6be22fd`. Inspected only. No tracked file changed.

The pipeline holds. Proof rejection, return approve / reject / restock, and refund all go through `OrderNotificationType` → `NotifyOrderCustomer::handle` → `OrderStatusNotification` (database, immediate) and `OrderStatusMail` (`ShouldQueue`). `DB::afterCommit` waits for the outermost commit, so a rolled-back staff action sends nothing (`test_the_notice_waits_for_the_commit_and_is_dropped_on_rollback`). Exceptions inside the callback are reported and do not fail the staff action (`test_a_notice_that_cannot_be_stored_never_breaks_the_staff_action`). The notice goes only to `$order->customer` when that relation is a `User`. An RMA refund is one `refunded` notice from `RecordOrderRefund`, not a second one from `ProcessReturnRequest::refund`. Refs are `payment_proof:{id}`, `return_request:{id}`, and `refund:{id}`. Old types still pass `ref = null`, and `toDatabase` omits the key, so `($data['ref'] ?? null) === null` still dedupes them. `alreadySent` does not use a JSON path: it loads `OrderStatusNotification` rows with `created_at >= order.created_at - 1 minute` and compares `order_id`, `type`, and `ref` in PHP. `notifications.data` is TEXT (`2026_08_04_082009_create_notifications_table`). The mobile list reads API `data.type` and maps `proof_rejected`, `return_approved`, `return_rejected`, `return_received`, and `refunded`.

`alreadySent` cost is the base query, plus one equality. It walks that customer's order-status notices since the order, via `cursor()`. It does not scan the whole table, and it does not get worse on PostgreSQL.

## Tests

SQLite (`phpunit.xml` default) and PostgreSQL 17.12 (`127.0.0.1:54329`, database `oceanmall_candidate_phpunit`): 15 passed, 94 assertions, both runs. That is the requested filter (12 tests: `StaffDecisionNotificationTest`, `OrderStatusMailTest`) plus the old-dedupe tests the filter does not name: `test_order_notifications_are_sent_once_without_a_json_path_query` (no `json_extract` / `->` on `notifications`, second `Paid` does not send), `test_the_order_mail_is_queued_and_the_in_app_notification_is_stored_at_once`, and `test_a_failing_notification_never_stops_checkout`. PHPUnit `force` is false, so the exported `DB_*` values were the ones under test. Staff tests read `ref` and `body` back out of `notifications.data` on both drivers.

## Failure 1 — refund copy says the money is already on its way

`OrderNotificationType::Refunded` title is "Dana dikembalikan". The body is "Pengembalian dana {amount} untuk pesanan {number} sudah kami proses via {method}. Waktu dana masuk ke rekening Anda tergantung bank atau penyedia pembayaran."

`RecordOrderRefund` with the default method `manual_bank_transfer` does not send a transfer. It writes an `OrderRefund` at status Refunded and a local successful refund transaction, then notifies. `bank_details` and the transfer reference are optional. The cpanel success text is "Refund berhasil dicatat ke buku besar" (`OrderFinanceOpsPanel::recordRefund`). A buyer still gets the title and the "masuk ke rekening Anda" sentence when no reference was stored.

A gateway refund is different: `refundPayment` must succeed before the row is saved, so "sudah kami proses via metode pembayaran semula" matches an accepted provider refund. The shared title and the "rekening Anda" sentence still say the funds have reached a bank account. Settlement has not happened, and the original method may be an e-wallet or QRIS.

`ReturnReceived` adds "Jika retur ini disertai pengembalian dana, kami kabari lagi saat dana dikembalikan." The follow-up is the refund notice above, fired when the ledger row is written, not when funds arrive. The "jika" does not promise that a refund will happen. "Saat dana dikembalikan" does promise that the later notice means the money was returned.

Buyer hit: every manual refund (the form default), and every return that is restocked and later refunded.

## Failure 2 — rejected-proof copy invents a payment deadline

`ProofRejected` always ends with "Unggah ulang bukti transfer yang benar di halaman pesanan sebelum batas waktu pembayaran."

The notice is sent only when `UploadPaymentProof::canUpload` is true: manual bank transfer, payment still pending, order not cancelled, completed, or archived. Re-upload on that order is real (web `order-show.vue` and mobile `order/[number].tsx`, and the mail links `account.orders.show`).

There is no payment deadline on that order. Manual is not an `ExpiresPayments` driver, so `orders:expire-unpaid` does not cancel it. `PaymentActions::methodData` returns title, description, and instructions, and no expiry. The order-page countdown applies only when the payment action kind is not `none`; manual is `none`. The mail panel prints "Bayar sebelum … pesanan dibatalkan otomatis" only when a deadline exists, so the panel stays quiet while the body still names a deadline.

Buyer hit: every rejected transfer proof tells them to re-upload before a deadline that will not cancel the order and is not shown.

## Failure 3 — a paid order can still be told to upload again

`VerifyPaymentProof::approve` locks the order with `lockForUpdate`. `reject` locks only the proof, then reads the order with `findOrFail` and calls `canUpload` on that read. `canUpload` is not checked again in the `afterCommit` callback.

On PostgreSQL READ COMMITTED:

1. Order is pending. Staff starts rejecting proof A, reads the order as pending, and registers the notice.
2. Before that transaction commits, another transaction marks the order paid (a second proof, or mark-paid) and commits.
3. The reject commits. The callback sends `proof_rejected`.

The order page then has no upload form. The buyer is told to upload again anyway. The sequential case is tested (`test_rejecting_a_stray_proof_of_a_paid_order_tells_nobody`). This is the overlapping case. The same window exists for a cancel that commits after the unlocked read.

Fix: lock the order in `reject` before `canUpload`, the same way `approve` does.

ACCEPT-WITH-FIXES
1. Refund title and body must not say the money has reached the customer's bank account unless a transfer or a settled provider refund actually did. A manual refund is a ledger row. Point the return-received follow-up at that same fact, not at funds arriving.
2. Drop "sebelum batas waktu pembayaran" from the proof-rejected body. Manual transfer has no such deadline.
3. Lock the order in `VerifyPaymentProof::reject` before deciding to notify.
