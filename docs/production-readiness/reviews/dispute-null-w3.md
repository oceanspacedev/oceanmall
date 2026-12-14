# Re-review: unknown dispute refund, pay-again skill

Reviewer: leaf. No commits. Candidate `b9a5031` (`qa/candidate`). Skill worktree `82c47c1` (`qa/l6-integrity`).

## A. Unknown dispute refund (`b9a5031`) — ACCEPT

`PaymentDispute::verifiedAmount()` returns the stored amount only when it is at least 1. Null, 0, and the Midtrans `-1` fraction sentinel are unknown. Both cpanel surfaces say "Nominal tidak diketahui" and show the order value. A refund of an unknown dispute uses a staff-entered integer from 1 through `RecordOrderRefund::MAX_AMOUNT` (2_147_483_647, the signed 32-bit `order_refunds.amount` column). The dispute row is not rewritten. `PaymentDisputes::resolveWithRefund` is gone. A known amount still refunds that amount in one click.

### No path books the order total for an unknown amount

The only dispute refunds are:

- `OrderFinanceOpsPanel::resolveDisputeRefund` (`app/Livewire/Shopper/OrderFinanceOpsPanel.php:217-230`). Unknown uses the validated `disputeRefundAmounts.{id}`. It does not read `price_amount`.
- The disputes-queue action `resolveRefundAction` (`app/Livewire/Shopper/Pages/PaymentDisputes.php:143-145`): `verifiedAmount() ?? (int) $data['amount']`. The amount field exists only when `verifiedAmount()` is null, and Filament's `integer()` / `minValue(1)` / `maxValue(MAX_AMOUNT)` run before the action (`vendor/filament/forms/src/Components/TextInput.php:84` adds the `integer` rule).

`RecordOrderRefund` does not fill a missing dispute amount. Callers that pass no dispute (the order page "Catat Refund" book, returns, tests) send their own amount. That book still prefills the remaining order balance and does not resolve the dispute. It is a separate form, the amount is visible, and a reason is required. It is not the old one-click dispute refund.

No HTTP controller refunds a dispute. A search for `resolveWithRefund` finds only the test that calls the removed method and then asserts no refund.

The dispute `forceFill` on both surfaces writes status, resolver, time, refund id, and notes. It does not write `amount`.

### Authorization unchanged

Both refunds still `abort_unless` admin or `orders-refund` (`OrderFinanceOpsPanel.php:209`, `PaymentDisputes.php:137`). The queue action's `visible()` uses the same gate. Removing `resolveWithRefund` drops a public method that had that same gate. A user with no role has `isAdmin()` false and `Gate::allows('orders-refund')` false; invoking the panel did not write a refund.

### Validation

Temporary probe, deleted after the run. Order is paid, `price_amount` 150000. Unknown dispute (null on the panel, `-1` on the queue). Each bad value left the dispute open, `payment_status` paid, and `order_refunds` empty.

| value | rule that rejected it | panel | queue |
|---|---|---|---|
| `10.5`, `"10.5"` | integer | yes | yes |
| `"150000abc"` | integer (not truncated to 150000) | yes | yes |
| `"1e5"` | integer | yes | yes |
| `-5`, `"-5"` | min | yes | yes |
| `2147483648`, `"2147483648"` | max | yes | yes |

`"40000"` on the panel records one refund of 40000 IDR and leaves `payment_disputes.amount` null. A second `resolveDisputeRefund` on the same component does not write another refund (the dispute is already `resolved_refunded`). The committed test covers a missing amount, `0`, a known 150000 one-click, and a queue payload of `amount: 1` on a known dispute, which still refunds 150000.

### Known amount unchanged

`verifiedAmount()` of 150000 is that 150000. The panel has no amount field. The queue ignores a submitted amount. `tests/Feature/Cpanel/PaymentDisputeUnknownAmountTest.php`: 9 tests, 153 assertions, passed.

### Concurrency

A second click in the same request sequence does not double-book. Two requests already inside `resolveDisputeRefund` before either commit can both pass the open check: it sits outside `RecordOrderRefund`'s order lock, the dispute row is not locked, and `order_refunds.payment_dispute_id` is only an index. That was already true for a known-amount dispute refund. Not introduced here.

### Foreign currency: not a release blocker

A known dispute of 12 USD on a paid 150000 IDR order one-clicks a refund of 12 stored as IDR. The dispute stays `amount` 12, `currency_code` USD. The order becomes `partially_refunded`. The screen shows `US$0,12` because `shopper_money_format` divides USD by 100; the ledger line is Rp 12. Confirmed on the order panel, then the probe was deleted. This is the previous known-amount path: the refund number is the stored integer, and `RecordOrderRefund` always writes the order's currency. This commit does not change that.

Who can store that row now:

- Komerce writes `currencyCode: (string) $order->currency_code` in every `RecordPaymentDispute` call (`MarkOrderPaidFromKomerce.php`). `remoteAmount()` reads a number, not a currency.
- Xendit does the same (`ConfirmXenditInvoice.php:174` and `:329`). `paidAmount()` is an integer. Checkout sends IDR.
- Midtrans stores `$status->currency` on an open-order mismatch (`SyncMidtransPayment.php:164-174`) and on late or double money (`:258`). `MidtransDriver::initiatePayment` throws unless the currency is IDR, and `MidtransSnapPayload` sends no currency, so a charge this app opens is IDR and its status currency is IDR. `tests/Feature/Midtrans/MidtransNotificationTest.php` builds a USD status body; that is not a charge the driver will create.

The gateway is not called (`manual_bank_transfer`, and Midtrans `supportsRefunds()` is false). Staff still send the transfer themselves. A later change can treat `dispute.currency_code` different from the order currency like an unknown amount. It does not have to land before release.

## C. `verify-order-payment-races` (`82c47c1`) — ACCEPT

`CreateKomercePayment.php` at candidate `b9a5031` is the same file as in `l6-integrity` (last change `5a3f206`). `handle` calls `initiatePayment` with no lock (`:30-40`), then under `lockForUpdate` throws `PaymentRetryRefused` when the order holds a capture (`:49-50`) or is closed (`:53-54`), and only then `persistResult` (`:57`).

The model matches that split. `RetryCreatesCharge` opens remote charge 2 and sets `chargeForClosed` when the order is already closed, with no lock across the call. `RetryPersists` (`OrderPaymentRaces.tla:541-547`) leaves `txn`, `ref`, and `ghost` unchanged when `RetryPersistRechecksOrder` and (`HoldsCapture` or `Closed`). `HoldsCapture` and `Closed` match `MarkOrderPaid::holdsCapture` / `isClosed` (`MarkOrderPaid.php:132-155`). The anchor `RetryPersistRechecksOrder` matches the candidate file. All 31 anchor rows match both worktrees, including candidate's later `MarkOrderPaidFromKomerce.php` (the verified-amount edit starts at line 239, below the cited lines).

D-L6-04 text now says Komerce is asked for a QR, `CreateKomercePayment.php:46-55` then refuses to save it, and `NoChargeForClosedOrder` still fails at `RetryCreatesCharge`. The corrected pointers match candidate: `MarkOrderPaid.php:65` is `isClosed`, `MarkOrderPaidFromKomerce.php:133` is the cancelled-order branch, `CancelOrderWithProviders.php:153` is the paid expiry return. `RecordOrderRefund` on candidate only adds `MAX_AMOUNT` after `5a3f206`; `StaffRefunds` models a status change, which that constant does not affect. The skill already says not to trust a pass while `git diff 5a3f206` of the modeled files is non-empty.

### StrictTiming does not hide the failure

`StaffRefunds` under `StrictTiming = FALSE` now excludes only `pcR = "create"`. `FALSE` is a subset of `TRUE`. The default check forces `TRUE` (`check.py:225`).

Default check, this run, TLC 1.7.4, Java 21, exit 1:

- Every guard on, including `RetryPersistRechecksOrder`.
- Payment API: all 12 rules, 232,321 distinct states.
- Manual: all 12 rules, 3,600 distinct states.
- QRISLY: only `NoChargeForClosedOrder`. The 10-step path pays charge 1, refunds while pay-again is in `create`, then "the retry opens charge 2 at Komerce". `ref` is still 1. The save is not in the trace. `chargeForClosed` becomes TRUE at `RetryCreatesCharge`.

With the new guard off and `StrictTiming = FALSE`, QRISLY breaks at the save: step 9 opens charge 2, step 10 refunds, step 11 saves it (`ref=2`). That is `retry-saves-charge-for-closed`. With every guard on and `StrictTiming = FALSE`, QRISLY holds all 12 rules (4,207,055 distinct states). The persist-time refund is refused; the create-gap failure stays visible on the default check. The other 17 mutants were not re-run.

### Safe for an operator

This commit's files are the skill, the TLA model, `anchors.tsv`, `mutants.tsv`, and `steps.py`. No keys, no passwords, no deletes, no database commands. `check.py` (unchanged here) downloads TLC 1.7.4 only when the pinned jar is absent, checks sha256 `936a262061c914694dfd669a543be24573c45d5aa0ff20a8b96b23d01e050e88`, and runs `java` with `shell=False`. The probe scripts this commit does not touch still bind `127.0.0.1` and database `oceanmall_l6_probe`, and `env.sh` does not print `.env`.

## Tests

Candidate, `b9a5031`:

`php -d memory_limit=1G vendor/bin/phpunit tests/Feature/Cpanel/PaymentDisputeUnknownAmountTest.php` — 9 passed, 153 assertions.

The validation, second-click, and USD cases above were a temporary test in that directory. It was deleted. It is not part of the 9.

`l6-integrity`: `python3 .claude/skills/verify-order-payment-races/scripts/check.py --out /tmp/oceanmall-review-tlc-dispute` — exit 1, as the skill says for the open D-L6-04 finding. Output is under `/tmp`, not in the worktree.

## Candidate worktree

```
git status --short
?? resources/js/actions/App/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.ts
?? resources/js/actions/App/Integrations/Csa/
?? resources/js/actions/Illuminate/Foundation/
?? resources/js/routes/cpanel/two-factor/
?? resources/js/routes/shopper/integrations/

git rev-parse --short HEAD
b9a5031
```

## l6-integrity worktree

```
git status --short
?? .claude/skills/verify-order-payment-races/scripts/__pycache__/
?? resources/js/actions/App/Integrations/Csa/
?? resources/js/routes/shopper/integrations/

git rev-parse --short HEAD
82c47c1
```

The review file is under `storage/app/private`, which is gitignored. The untracked Wayfinder files and the skill `__pycache__` were already in the worktrees.
