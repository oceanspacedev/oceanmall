# Independent review of Claude's L6 diff

Reviewer: OpenAI GPT-6.2 Astra (Devin). Implementation under review: Claude
Opus 5.5, merge base `df0316d`, product commits through `80983cb`.
Verdict: **do not accept those commits alone as proof of payment integrity**.

| Finding | Failure and disposition |
|---|---|
| High, D-L6-04, open | `RetryKomercePayment.php:65-78` checks before remote creation. During that call the old QR can settle and staff can refund the sale. `CreateKomercePayment.php:51-73` still records a pending replacement. Confirmed by `evidence/L6-11.txt`, the strict TLC result and a current read of PostgreSQL. QRISLY disabled on the available account. Not proof of a second actual debit. |
| High, D-L6-06 | `c2643ad` handles a different reference on an already-settled order, but its `recordDoublePayment` treated an unavailable read as successfully handled. Both controllers therefore could return 200 without verifying the money. The same unknown read in `handleCancelledOrder` was also acknowledged. Local real endpoint: 200 offline before, 503 offline after, 200 for a verified result. `45abe78` propagates unknown status and refuses success when a required dispute write fails. |
| High, D-L6-07 | If an ordinary duplicate entered `MarkOrderPaidFromKomerce` before settlement but reached the order lock *after* the first capture had been refunded, the old `CANCELLED_ORDER` branch unconditionally raised a paid-after-cancel dispute. Finance would see a second refund candidate for an already-refunded charge. The red test observed one false dispute. `3bda2f1` checks the actual captured reference and reuses the verified amount. PostgreSQL: one capture + one refund + zero disputes. |
| High, D-L6-08 | In `cb56d8e`, the no-initiation branch checks transactions and then refreshes the order. Settlement is not protected by the retry/cancel cache lock. If the refreshed object was already paid, the old local cancel treated it as a deliberate paid cancellation; partial/full refunds were not refused either. Three red action-level regressions. `8a0ec3b` checks **new + pending under the database row lock** for both local-only scheduler paths. It does not change staff cancellation or an intentional Stripe full-refund cleanup. |

`MarkOrderPaid.php` itself takes the order lock before classifying closed,
paid or partially refunded; the changed guard correctly preserves partial
refunds. The manual regression in `39bffe5` covers the neutral transition,
**not** the proof-row state or L2's later implementation. No L2/L3 file was
edited by this reviewer. `80983cb` acquires the coupon lock before adjustment
FK writes; the after-fix PostgreSQL traces reach the coupon limit under both
cache backends, unlike the before-fix deadlock traces.

The old L6-03 trace was not a pass: both staff and callback waited on the
same provider gate, which the main script released only after the staff
call completed. The corrected test releases after **both arrivals**, asserts
the end states, and preserves the original 500 trace. L6-09's after-fix run
takes a different interleaving: cancellation is refused by the new lock. It
still validates accounting for both references; the targeted PHP regression
exercises losing the order lock.

The default formal run previously excluded a refund during issuance. A
pending edit also assigned the publication history flag while requiring it
to remain unchanged in that step. The current model removes that accidental
constraint and checks real timing by default. The 16 negative controls
include 15 guard mutations and one known finding; they are not 16 product
defects. A cache lease that expires mid-HTTP call, never-initiated orders,
provider outage recovery and failures writing a dispute are outside the
strict model. No bank or courier settlement was observed.

## Independent review and serviceable expiry follow-up

Grok 4.7 accepted `45abe78` (unknown secondary/late capture read is
retryable) and `3bda2f1` (same refunded capture is not a new dispute).
It requested changes to `8a0ec3b`. The local expiry guard was correct,
but the three serviceable drivers shared a finalization path with staff
cancellation. A cached payment lock does not exclude settlement or refund.
The coupon listener already preserves refunded uses; the damaging local
write was cancellation of the order and release of unshipped stock.

`85f6488d47102771b1423306e01f3f1f3b9737f6` carries scheduler intent
through all three implementations to the existing locked New + Pending
guard. Staff requests explicitly retain their separate semantics and do not
depend on the reason text. Stripe post-refund cleanup is unchanged.
`4edba5694a2d5bc11d4a524d5b36845b1c4e6525` adds the modeled serviceable
expiry invariant and guard-removal control. Test bounds and red/green results:
`evidence/L6-16.txt`. No disposition change to D-L6-04.

`4e06b277e55c2ffb41db107daa5414b9c1b1df9b` explicitly checks cumulative
full-refund cancellation through the Stripe webhook after a partial refund.
The parent still owns different-family re-review of the new diffs and
any integrated checks. Grok's prior review is not an approval of them.

## R3 disposition

Grok's second review accepted `4edba56`, `4e06b27` and `0a65061`, but
rejected `85f6488` as a complete expiry fix. Its 11-case SQLite probe had
observed provider POSTs and false disputes, although its local-state
assertions passed. Astra migrated the observations into failing assertions
and added controls for different captures, signed redelivery, and the
second Midtrans read. The 31-case matrix found a separate failure: when
another charge won, an `already_processed` verdict could hide extra money.
See D-L6-09/10/11 and `evidence/L6-17-matrix.tsv`.

`13546dc` preserves the locked final local write and rechecks eligibility
after the provider read before expiry dispatch. No new row lock or SQL
transaction spans HTTP. `OrderPaymentLock` still excludes retry, not
incoming settlement/refund. A payment may commit after the last local
read or while a provider handles the POST. DB locks alone cannot prevent
a customer paying at the provider. No provider-side conditional operation
or guarantee on ambiguous timeout responses was verified. Komerce's
existing best-effort remote cancellation behavior is not proof of success.
If stronger guarantees are required, decide provider-specific conditional
close/reconciliation semantics before relying on them. No such change was
assumed here.

Xendit and Midtrans classify verified money by order, driver, reference,
transaction type and success. A repeat is not a new dispute; another paid
reference still needs a finance record; real late money after unpaid expiry
is not allowed to revive the sale. Faked HTTP does not establish that a bank
accepted or reversed any money. The PG barrier checks a specific schedule
and no blocked worker in that schedule, not deadlock freedom in general.
`6036d37` corrects model reporting/bounds, not the QRISLY rule. Parent owns
independent different-family review; neither implementation nor test success
changes L6-11/L6-14 from FAIL.
