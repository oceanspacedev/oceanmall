# Integration candidate

Branch `qa/candidate`, worktree `oceanmall-qa-lanes/candidate`, app http://127.0.0.1:8180
(PostgreSQL database `oceanmall_candidate`, Redis). Started from the hub `qa/production-readiness`
at `9598192`, which already holds the dependency upgrade (lane L5A).

## Merge log

| Order | Branch | Head merged | Result |
|---|---|---|---|
| 1 | `qa/l1-prepaid` | `7831ff7` | clean |
| 2 | `qa/l6-integrity` | `000e26f` | clean |
| 3 | `qa/l3-admin-catalog` (contains `qa/l5-security` `d510d02`) | `fdb3c0c` | clean |
| 4 | `qa/l7-parity` | `1222b42` | clean |
| not yet | `qa/l2-cod-finance` | `d0be5e3` | conflicts, see below |
| not yet | `qa/l4-android` | lane still running | |
| never | `proposal/staff-2fa-enrolment` | | parked, not accepted |

Merged by the hub on 2026-12-11 at 18:15 WIB. No conflict needed a decision so far.

## Open conflict

`app/Integrations/Komerce/Services/KomerceDeliveryFulfillment.php`: lane L1's `1fd5414`
(D-L1-003, Store Order `grand_total` is the order lines plus shipping, for prepaid orders with a
coupon) against lane L2's `dabca60` (D-L2-004, a COD parcel is booked at the checkout amount, with
`cod_value` equal to `grand_total`). Each was proven on the real Komerce sandbox. The resolution
must keep both, be proven with one prepaid and one COD order with a coupon on the sandbox, and be
reviewed by a model from another vendor than the one that writes it.

## Checks on the four merged lanes (head `2f4b690` plus the lint fix)

| Check | Command | Result |
|---|---|---|
| PHPUnit, SQLite | `php -d memory_limit=1G vendor/bin/phpunit` | 1548 passed, 0 failed ([phpunit-sqlite.txt](phpunit-sqlite.txt)) |
| PHPUnit, PostgreSQL 17 | same, with `DB_CONNECTION=pgsql` and database `oceanmall_candidate_phpunit` | 1547 passed, 1 skipped, 0 failed ([phpunit-postgresql.txt](phpunit-postgresql.txt)) |
| ESLint | `npm run lint:check` | clean after one formatting fix in the formal check's view module ([lint.txt](lint.txt)) |
| Composer install, `npm ci`, `npm run build`, migrate | | all succeed, nothing to migrate |

## Not done yet

- The storefront browser suite and the lanes' readiness specs against :8180.
- The three probe tests in `docs/production-readiness/reviews/l2-r1-probe-tests.php.txt`: they need lane L2.
- The two sandbox orders with a coupon, and `php scripts/qa/reconcile.php` afterwards.
- Hidden conflicts to check once L2 is in: `MarkOrderPaid` (L6) with L2's `6ad6f7d`, refund
  counting (L1 `a110abe`, L2 `7aeddd9`), cart at sign-in (L1 `b0335c5`, L4 `351677c`).
- The cross-vendor reviews in `briefs/wave3.md` (hub). Nothing here is accepted for release
  until they are in.
