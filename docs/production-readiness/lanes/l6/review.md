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

**Review still required:** `45abe78`, `3bda2f1`, `8a0ec3b` are this
reviewer's fixes, not independently approved fixes. The parent owns an
independent review of these diffs and the final integrated L2 proof path.
