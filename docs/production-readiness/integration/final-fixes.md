# Fixes after the final verification

**Goal:** fix the three defects that [final-verification.md](final-verification.md) found
(D-FV-001, D-FV-002, D-FV-003), each with a regression test that fails before the fix. Also fix the
reconcile checker's false flag on PPN-exclusive orders. Branch `qa/candidate`, on top of `a7d31df`.
Evidence is in [final-fixes/](final-fixes/).

## Fixes

| Defect | Commit | Change | Regression test | Before → after |
|---|---|---|---|---|
| D-FV-002 (high) | `8658be8` | The `users` provider is now `active-eloquent` (`App\Auth\ActiveAccountUserProvider`). `retrieveById` and `retrieveByToken` return no user for a suspended or anonymized account. The web guard resolves a session id and a remember-me cookie through these two lookups, so every session the account holds becomes a guest on its next request, on any session driver. Login and password reset look users up by credentials, so they are unchanged and login still says why it refuses. | `tests/Feature/Security/RevokedAccountSessionTest.php`: real `/login`, then the cookie is replayed with the guards and session store rebuilt. Covers the cpanel anonymize action, `suspend()`, and a remember-me-only cookie, under the `database` and `file` drivers. | 4 of 6 failed: `file` kept both sessions (200), and remember-me survived suspension on both drivers (200), which the final run had not seen. After: 6 of 6. On the real stack with Redis sessions, the old cookie gets `302 /login` (`final-fixes/l3-029-rerun.txt`). |
| D-FV-001 (medium) | `621ffac` | The checkout gets `totalTaxLabel` from `total_tax_label()`. It is "termasuk pajak" once a tax is computed, because both modes put it in the total. Before an address, it is the store's price label. It is empty when the country has no tax zone. `current_tax_label()` also returns empty there now, where it used to say "belum pajak". The label is used by the checkout summary, the place-order bar and the Stripe form. Amounts are unchanged. | `tests/Feature/Shop/TotalTaxLabelTest.php`, three cases: inclusive, exclusive, no tax zone, each before and after the address. Also `l3-027-tax-modes.readiness.ts` now asserts the rendered term. | Old label, exclusive with an address: "belum pajak" over Rp 123.210 + shipping. No tax zone: also "belum pajak" (`final-fixes/d-fv-001-before.txt`). After: 3 of 3 pass. The real page shows `Total termasuk pajak Rp 134.210` (`final-fixes/l3-027-rerun.txt`). |
| D-FV-003 (low) | `6eb8c68` | `OverrideAllocationController` validates `reason` the same way the cpanel card does (nullable string, at most 255) and passes it to `OverrideAllocation::handle()`. | `OverrideAllocationTest::test_override_route_records_the_reason_in_the_audit_row` | Before: `payload.reason` was null. After: the audit row keeps the trimmed reason, and 256 characters gets a 422. |
| Reconcile gap | `19e478b` | `scripts/qa/reconcile.php` reads each item's stored tax line, which holds rate and amount. When the amount matches the exclusive formula, the expected total adds the order's `tax_amount`. An inclusive order keeps the old strict sum. | Candidate database before and after, plus a mutation run | Before: 21 orders, 1 false flag on ORD-20261212-000079. After: 21 orders, then 22 with the new exclusive order 085, 0 violations. A copy with 079's price raised by 1 flags it (`final-fixes/reconcile-mutation.txt`). |

`703e522` corrects the L3-029 spec. It now hard-expects the 302. Its old "still signed in" line
searched server HTML for a password input, which the client-rendered login page never has, so it
always printed true.

Three test doubles in `MultiPackageCheckoutTest`, `KomerceCheckoutTest` and `RajaOngkirRatesTest`
returned arrays from `CartManager::calculate()`. The real method returns the context object, so
these doubles now return an object.

## Verification

- PHPUnit on SQLite, the full suite with `php -d memory_limit=1G vendor/bin/phpunit`: 1603 passed,
  0 failed ([final-fixes/phpunit-sqlite.txt](final-fixes/phpunit-sqlite.txt)).
- PHPUnit on PostgreSQL 17, the six touched test files, with `DB_CONNECTION=pgsql` and database
  `oceanmall_candidate_phpunit`: 52 passed
  ([final-fixes/phpunit-postgresql-touched.txt](final-fixes/phpunit-postgresql-touched.txt)). A
  side run with the SQLite-only pragma test skipped that test, which shows the run used pgsql.
- `npm run lint:check` and `npm run build` exit 0. The build's Wayfinder churn was reverted.
- `npm run types:check` reports 5 errors, all in files this work does not touch (`profile.vue`,
  `product.vue`, two readiness specs). They are pre-existing.
- Readiness specs L3-027 and L3-029 ran on :8180 (PostgreSQL, Redis) and passed. The services
  were stopped afterwards, as they were found. The specs append to `final/`. Those files were put
  back, and the new runs are in `final-fixes/`.

## Open

- Unsuspending an account lets a session or remember-me cookie that is still alive sign in again.
  Under Redis or file sessions that means a session idle for less than `SESSION_LIFETIME`, and a
  guest request during the suspension keeps it alive. The database driver still deletes session
  rows at suspension, but it does not cycle the remember token. Access is refused for as long as
  the account is suspended or anonymized. Ending sessions for good would need a per-account
  session version column. That is an owner decision.
- D-L3-011 (the API cart reports `tax_inclusive` from arithmetic before an address) was not touched.
