# OceanMall production readiness report

Last updated 2026-12-11 12:45 WIB. Branch `qa/production-readiness`, based on `origin/staging` `de63c69`.

## Recommendation

**Not decided yet. The scenario lanes are still running.**

As of this update the `staging` head itself is not releasable: its CI is red, so the last two
commits (2,932 added lines) were never built or tested in CI. The fix is on this branch only.

## Where the run stands

| Criterion | State | Evidence |
|---|---|---|
| 1. Local setup reproducible | VERIFIED on nine environments | [SETUP.md](SETUP.md), `scripts/qa/from-zero.sh` |
| 2. Web builds and runs | VERIFIED | `evidence/setup/07-npm-build.txt`, storefront and `/cpanel` answer 200 |
| 2. Android builds and runs | NOT TESTED yet | lane L4 running |
| 3. Launch-critical flows | NOT TESTED yet | lanes L1 to L4 running |
| 4. Komerce sandbox | connectivity VERIFIED, flows NOT TESTED yet | `evidence/komerce/` |
| 5. Cross-module consistency | NOT TESTED yet | lane L6 builds the reconcile check |
| 6. Money and stock accuracy | NOT TESTED yet | lanes L1, L2, L6 |
| 7. No release blockers | 2 high defects found: CI red (fixed here, not yet on `staging`) and vulnerable dependencies (open) | [defects.tsv](defects.tsv) |
| 8. Security boundaries | NOT TESTED yet | lanes L5A and L5B running |
| 9. Failure and recovery | NOT TESTED yet | lanes L1, L2, L4 |
| 10. Nothing regressed | PHPUnit 1438/1438 on SQLite, 1423/1438 on PostgreSQL; Playwright 23/24 | `evidence/baseline/` |
| 11. Risks documented | in progress | this file |

## Local setup

One command builds a working environment from tracked files: see [SETUP.md](SETUP.md).

## Feature and business flow coverage

Each lane writes its feature inventory and scenario list from the code before it runs anything.
They merge into [`scenarios.tsv`](scenarios.tsv) as lanes report.

| Lane | Scope | Stack | State |
|---|---|---|---|
| L1 | Prepaid lifecycle: VA and QRIS, booking, tracking, receipt, expiry, cancel, refund | PostgreSQL + Redis | running |
| L2 | COD, manual transfer, returns, refunds, finance and exports | PostgreSQL + Redis | running |
| L3 | Catalog, inventory, promotions, settings, roles and permissions | PostgreSQL + Redis | running |
| L4 | Android app on an emulator, agreement with the Web app | SQLite | running |
| L5A | Dependency advisories and upgrades | SQLite | running |
| L5B | Authorization and access boundaries, API contract | SQLite | running |
| L6 | Money, stock and concurrency; formal check of order state | PostgreSQL | running |
| L7 | PostgreSQL test suite, Octane, config cache, production seed, scheduler, load smoke | PostgreSQL + Redis | running |

## Scenario results

None reported yet.

## Defects

Full list with evidence: [defects.tsv](defects.tsv).

| Id | Severity | State | What |
|---|---|---|---|
| D-001 | high | fixed here (`86609c1`) | CI red on `staging`: ESLint fails, so build and PHPUnit never ran for two commits |
| D-010 | high | open, lane L5 | Known vulnerabilities in locked dependencies: PHP 2 critical and 18 high, web npm 3 critical and 8 high, mobile npm 2 critical and 10 high. CI hides the PHP audit |
| D-003 | medium | fixed here (`7ac5e1a`) | Test suite stalls 30 s per unfaked provider call on Macs with Herd or Valet |
| D-009 | medium | fixed in the setup script, README open | README never runs `storage:link`, so no product image is served on a fresh environment |
| D-011 | medium | open, lane L7 | 14 of 1438 tests do not pass on PostgreSQL, the production database. First read: test assumptions, not product faults |
| D-005 | medium | open | `vue-tsc` fails with 3 type errors and CI does not run it |
| D-004 | low | fixed here (`b72548e`) | `composer.lock` out of date with `composer.json` |
| D-002, D-006, D-007, D-008, D-012 | low | open | README clone URL, warehouse seeded without pin point, SQLite lock on the default dev setup, build rewrites tracked files, a racy Playwright checkout test |

## Komerce sandbox validation

Verified against the real sandbox on 2026-12-11 (`evidence/komerce/`):

| Product | Result |
|---|---|
| Shipping Cost (`rajaongkir.komerce.id`) | entitled, answers 200 |
| Shipping Delivery (`api-sandbox.collaborator.komerce.id`) | entitled, answers 200 |
| Payment API (sandbox) | entitled, method catalog answers 200 |
| QRISLY | not configured: `KOMERCE_QRISLY_QRIS_ID` is empty, so QRIS goes through the Payment API |
| Plan inferred by the app | komship |

Not verifiable from a laptop: real webhook delivery. Komerce cannot reach `127.0.0.1` and no
webhook URL is registered. Webhook handling is exercised with locally signed requests and
`komerce:simulate-payment`, and every such result is labelled simulated.

## Regression results

| Suite | Result | Where |
|---|---|---|
| PHPUnit on SQLite | 1438 passed, 10,537 assertions, 123 s | `evidence/baseline/phpunit-after-hermetic-hosts.txt` |
| PHPUnit on PostgreSQL 17 | 1423 passed, 4 failed, 10 errors, 1 skipped (D-011) | `evidence/baseline/phpunit-postgresql.txt` |
| ESLint | clean after D-001 | `npm run lint:check` |
| vue-tsc | 3 errors (D-005) | `npm run types:check` |
| Mobile typecheck, format, colour tokens | pass | `cd mobile && npm run check` |
| Mobile unit tests | 31 passed | `cd mobile && npm test` |
| Playwright storefront suite (24 tests) | 23 passed, 1 failed (D-012) | `evidence/baseline/playwright-storefront.txt` |
| Dependency audits | PHP 166 advisories, web npm 27, mobile npm 25 (D-010) | `evidence/security/composer-audit.json` |

## Remaining risks and blockers

Found so far. The app's own `php artisan komerce:uat` reports the first four.

- No error monitoring is configured (no Sentry, Pulse, Horizon or Nightwatch), and a failed AWB
  booking is visible only in shipment metadata.
- No database backup package or backup job exists.
- No load test has been run. The README states a 500 concurrent user target.
- `KOMERCE_WEBHOOK_SECRET` is empty in the operator's `.env`. Production needs it, plus a public
  HTTPS webhook URL registered in Collaborator.
- QRISLY cannot be tested until a QRIS id exists.
- Shipping Cost has no sandbox. Its key has a daily quota that every test run shares.

## Needs the operator

- Authorize the attached Android phone for USB debugging if tests on a real device are wanted.
  The run uses an emulator meanwhile.
- A public tunnel URL registered in Collaborator, if real webhook delivery must be observed.
- A QRISLY QRIS id, if QRISLY is in scope for launch.

## Go-live checklist

Drafted when the lanes report.
