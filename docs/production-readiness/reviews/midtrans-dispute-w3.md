# Review: verified dispute amounts, parcel labels, payment-race skill

Reviewer: leaf. No commits. Candidate HEAD `d3b0353`. Tests below were run in the candidate worktree with `php -d memory_limit=1G vendor/bin/phpunit`.

## A. Verified late/double money — CHANGES NEEDED

Range `2003563..d3b0353` (`9a076bb`, noted in `d3b0353`). The storage change does what the earlier review asked. The cpanel refund of a null amount does not.

### What holds

`SyncMidtransPayment::classifyVerifiedPayment` records `$status->amount`, `$status->currency` (order currency only when the status has none), and `$status->raw`. It no longer writes the order total as the paid amount. `MidtransClient::core()` throws `MidtransApiException` when the answer's `order_id` is a non-empty string and, after trim, is not the id that was queried. `fetch()` turns that into `lookup_failed`: the webhook answers 503 (`MidtransNotificationController`), and `ExpireMidtransOrder` does not cancel. Komerce paid-after-cancel calls `remoteAmount()` and stores null when no numeric amount is present. Xendit was already on the verified amount: `XenditOrderPayment::paidAmount()` returns null when neither `paid_amount` nor `amount` is numeric, and `ConfirmXenditInvoice` stores that value.

`tests/Feature/Midtrans` and `tests/Feature/Orders/SettlementDuringExpiryTest.php`: 96 tests, 784 assertions, passed. That includes the new dispute rows (175000 IDR, 12 USD, missing `gross_amount`), a status answered for `ORD-2026-0002`, expiry that settles a real settlement, expiry that cancels after a 404, and the failed-lookup expiry. The Komerce no-amount paid-after-cancel test passed with them.

### Edge cases that are not failures

- Missing or blank `order_id` is still accepted (`answeredFor !== ''`). It has to be: `notFoundBody()` is `status_code` 404 with no `order_id`, and expiry of a Snap page the customer never opened depends on that. A settlement body that simply omits `order_id` would still be applied. Midtrans success bodies include `order_id`, so this is not a production miss. Rejecting every empty `order_id` would leave those unpaid orders stuck.
- Surrounding whitespace is trimmed on the query and on the answer, so they still match. Comparison is case-sensitive: `ord-2026-0001` against `ORD-2026-0001` is `lookup_failed` (503, no local cancel). That does not apply the other order. These order ids are the submitted order number, which Midtrans echoes.
- An attempt id is matched in full. A status for `ORD-2026-0001~2` does not apply to `ORD-2026-0001`, and the reverse is the same. `test_a_second_paid_attempt_is_reported_not_applied_twice` fakes each lookup with its own id and passed.
- A non-string `order_id` (JSON number) is treated as missing and accepted. This store's ids are `ORD-…` strings, so that is not a hit.

### Failure: null amount is shown as Rp 0 and refunded as the order total

The new rows store `amount = null` on purpose (`payment_disputes.amount` is nullable). The queue and the order panel were not updated. Both print `(int) ($amount ?? 0)`, which is Rp 0. Both refund buttons then substitute the order total, and the button on the order page has no amount field.

Reproduction, double payment (the paid-after-cancel case books the same refund and does not flip a voided order):

1. Order `ORD-2026-0001`, `price_amount` 150000, `payment_status` paid, with a successful capture on `ORD-2026-0001~2`.
2. Status of `ORD-2026-0001` is `settlement` and has no `gross_amount`. This is the third row of `unapplicableMoney()` in `MidtransNotificationTest`, which passed: dispute `amount` null, `expected_amount` 150000.
3. `/cpanel` order finance panel renders Nominal as Rp 0 (`resources/views/shopper/livewire/order-finance-ops-panel.blade.php` line 25). The disputes table does the same (`PaymentDisputes.php` line 81). `expected_amount` is not shown.
4. One click on "Catat Refund Sengketa" calls `OrderFinanceOpsPanel::resolveDisputeRefund` line 214: `amount = (int) (null ?? price_amount)` then `max(1, amount)`. The disputes-page modal (`PaymentDisputes.php` lines 132 and 192) does the same and never shows the figure.
5. `RecordOrderRefund` writes a refund of 150000. Because the order is paid, lines 158–164 set `payment_status` to refunded.

Staff are looking at Rp 0 and the books record a full refund of a payment whose amount the provider did not confirm. The same click on a Komerce paid-after-cancel with no amount field (the new `KomerceCheckoutTest` row) books 100000 while the screen says Rp 0. The refund is a manual ledger entry (`manual_bank_transfer`), not a gateway call. On a paid order it still changes payment status.

A second value the new Midtrans path stores is the parser sentinel. `MidtransTransactionStatus::amount()` returns `-1` when `gross_amount` has a non-zero fraction (`"150000.50"`). The dispute column gets `-1`. The same refund does `max(1, -1)` and books Rp 1, which marks a paid order partially refunded. Whole rupiah (`"150000.00"`) parse correctly; the USD test uses `"12.00"` and stores 12. The sentinel is the problem, not a normal IDR settlement.

Smallest fix: keep storing null. In `PaymentDisputes` (both refund actions), `OrderFinanceOpsPanel::resolveDisputeRefund`, and the blade Nominal line, show "Nominal tidak diketahui" when `amount` is null, and do not refund until someone enters an amount. Treat `amount < 1` (the `-1` sentinel and a literal 0) the same way. Do not put the order total back into the dispute row.

## B. Parcel status labels (`de37c58`) — ACCEPT

`formatShipmentStatus` lowercases the value and maps the eight statuses in `NormalizeShipmentStatus::STABLE`:

| stored | label |
|---|---|
| pending | Menunggu |
| labeled | Menunggu penjemputan |
| picked_up | Dijemput kurir |
| in_transit | Dalam perjalanan |
| delivered | Tiba di tujuan |
| delivery_failed | Pengiriman gagal |
| returned | Dikembalikan |
| cancelled | Dibatalkan |

Those strings match `mobile/lib/format.ts` `STATUS_LABELS` for the same keys. The customer order page reads `order_shipments.status`. Writers (ensure, label/pickup, tracking refresh, KiriminAja reconcile, cancel, confirm-received, reship) store that vocabulary. `RefreshShipmentTracking` says it always normalizes, and it maps Shopper's `at_sorting_center` and `out_for_delivery` to `in_transit` before save. `MirrorManualShopperShipping::status()` does the same fold. `Labeled` / `Delivered` / `Pending` hit the map because of `toLowerCase()`. Anything else still title-cases, which is the old fallback.

`ready` is still a status staff code treats like pending (`OrderShipmentOpsPresenter` says "Menunggu resi"). Nothing in `app/` writes it; the normalizer turns an incoming `ready` into `pending`. A leftover row would still show "Ready". That is not one of the statuses this commit was fixing.

The readiness log failure of `09-shipment-status-labels.readiness.ts` is a login redirect to `/login`, not a wrong label.

## C. `verify-order-payment-races` — CHANGES NEEDED

Reviewed the skill as it sits in `/Users/apriansyahrs/Documents/Code/oceanmall-qa-lanes/l6-integrity` (introduced by `d8267e8`, extended by `ec198fb`, then edited further; sync commit in the file is `13546dc`).

### Safe

`check.py` downloads TLC 1.7.4 from the pinned GitHub release into `~/.cache/oceanmall-formal`, checks sha256 `936a262061c914694dfd669a543be24573c45d5aa0ff20a8b96b23d01e050e88`, and only then runs `java` with `shell=False`. A bad jar is refused. The skill files contain no API keys or passwords. `scripts/qa/l6/env.sh` (which `servers.sh` sources) sets a local probe password `oceanmall_qa_local` and fake Komerce keys, forces `127.0.0.1:54329` / database `oceanmall_l6_probe`, and does not print `.env`. `servers.sh up|down` only starts or kills the probe port (default 8168 and 8169). The only truncate is the fake Komerce state file. Anchors: every row in `anchors.tsv` matches the current code (0 missing).

### Failure: D-L6-04 says the replacement QR is saved

`SKILL.md` findings say a refund during pay-again leaves "A new pending QR is saved on the refunded order." `CreateKomercePayment::handle` (the file the rule table cites at line 51) calls Komerce first, then under the order row lock throws `PaymentRetryRefused` when the order holds a capture or is closed, and does not call `persistResult`. The customer is not shown that QR. The provider charge from `initiatePayment` still exists; the local row does not.

`RetryPersists` in `OrderPaymentRaces.tla` still always sets `txn[2] = "pending"`, `ref' = 2`, and `chargeForClosed` when the order is closed. A trace that includes persist will not replay. The shortest break is earlier: `RetryCreatesCharge` sets `chargeForClosed` when the order is already closed, which still matches "opened at Komerce". `git diff 13546dc -- CreateKomercePayment.php` is the lock above (20 lines). The skill already says not to trust a pass while that diff is non-empty; the findings section states the old save as a current product bug.

Smallest fix: in the D-L6-04 bullet, say Komerce is asked for a new QR and `CreateKomercePayment.php` lines 46–55 then refuse to save it. In `RetryPersists`, skip the local txn/ref write when the order is closed or holds a capture, the way that lock does. Leave `RetryCreatesCharge` setting `chargeForClosed` so the rule still fails for a charge opened at the provider.

Stale pointers, not a separate verdict: `ExpiryNeverCancelsPaid` cites `CancelOrderWithProviders.php:135` (`return $result`); the paid check is line 153. `CancelledOrderNeverPaid` cites `MarkOrderPaidFromKomerce.php:205` (`throw_if` inside `recordDoublePayment`). The anchors, not those line numbers, are what turn the guards on.

## Tests

Candidate, `d3b0353`:

`php -d memory_limit=1G vendor/bin/phpunit tests/Feature/Midtrans tests/Feature/Orders/SettlementDuringExpiryTest.php` — 96 passed, 784 assertions.

The Komerce filter `test_money_after_cancellation_without_a_verified_amount` and `test_money_captured_after_cancellation_raises_an_alert` passed in the same run as the new Midtrans rows (12 tests, 60 assertions).

## Candidate worktree

```
git status --short
?? resources/js/actions/App/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.ts
?? resources/js/actions/App/Integrations/Csa/
?? resources/js/actions/Illuminate/Foundation/
?? resources/js/routes/cpanel/two-factor/
?? resources/js/routes/shopper/integrations/

git rev-parse --short HEAD
d3b0353
```

The review file is under `storage/app/private`, which is gitignored, so it does not appear above. Those untracked Wayfinder files were already in the worktree; this review did not add them.
