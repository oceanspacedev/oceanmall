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

## Round 2: the independent review

**Goal:** fix what the independent review of `a7d31df..66166c3` (another model family, verdict
CHANGES NEEDED) found in D-FV-002, D-FV-001 and the reconcile checker, each with a regression test
that fails before the fix. The review is in private storage, outside this branch. D-FV-003 was
accepted and is unchanged. Each finding was checked against the code first. All were confirmed.
Evidence is in [final-fixes/round-2/](final-fixes/round-2/).

| Finding | Commit | Change | Regression test | Before → after |
|---|---|---|---|---|
| D-FV-002 #1 (high): an anonymized account could still get a mobile token, and Sanctum loads a token's owner past the user provider | `aa37944` | Web login (`FortifyServiceProvider`) and API login (`AuthController::login`) refuse an `accessRevoked()` account. A suspended one keeps its message, and an anonymized one fails like a wrong password. `Sanctum::authenticateAccessTokensUsing` rejects a token whose owner is revoked. | `tests/Feature/Security/RevokedAccountLoginTest.php` (9) | 6 of 9 failed: anonymized web login signed in, API login gave a token (200), and a token issued after suspension or anonymization authenticated (200). After: 9 of 9 (`round-2/d-fv-002-login-before.txt`). |
| D-FV-002 #2 (high): the old session kept the cart and its address | `aa37944` | New `App\Http\Middleware\EndRevokedSession`, in the web group and on the priority list ahead of `auth`, so it runs after CSRF and before `auth`, the cart and Inertia. A session that names an account the user provider refuses (signed in, remember-me, or a pending two-factor `login.id`) is invalidated, so the store destroys it and it gets a new id and CSRF token, and its remember-me cookie is expired. `ActiveAccountUserProvider` stays the decider and the backstop. | `RevokedAccountSessionTest`: the old cookie's `/cart` after suspension or anonymization (database and file drivers), a `PATCH /cart/{line}` after suspension, remember-me cookie expiry, and a session ended during suspension that stays ended after unsuspend (14) | 8 of 14 failed. On the file driver the old cookie still rendered the cart address after suspension or anonymization, raised a line's quantity from 2 to 3, and signed in again after unsuspend. The remember-me cookie was never expired. After: 14 of 14 (`round-2/d-fv-002-session-before.txt`). |
| D-FV-002 #3 (medium): a pending two-factor challenge finished after suspension | `aa37944` | The same middleware ends the session that holds the pending `login.id`, so Fortify finds no challenged user. No code is spent and `Login` (the cart merge) does not fire. | `RevokedAccountLoginTest::test_a_pending_two_factor_challenge_does_not_finish_after_the_revocation` (suspended, anonymized) | Before: signed in. After: a guest, no `Login` event, and the recovery code is unspent. |
| D-FV-002 #4 (low): `*@anonymized.local` is an unenforced reserved namespace | none | No explicit anonymization marker exists. Shopper's anonymize action only rewrites fields (`Customers/Show.php`). Following the brief, no new rule about the domain was added. See Open. | none | unchanged |
| D-FV-001 (medium): a zero tax after the address said "belum pajak" | `22c3c99` | `total_tax_label($taxTotal, $cart)` falls back to the price convention only before the cart has a tax destination, the shipping country that `CalculateTax` needs. After that, a zero tax gets no label. | `TotalTaxLabelTest`, new case `0% exclusive` | Before: `belum pajak` over a final Rp 111.000. After: empty. 4 of 4 pass (`round-2/d-fv-001-before.txt`). |
| Reconcile (medium): mode assumed inclusive when the formulas coincide | `a8ca60d` | `scripts/qa/reconcile.php` checks the total strictly only when the order has no tax or its tax lines prove one mode. Otherwise it prints an `AMBIGUOUS` line, which is neither a pass nor a violation and exits 2 when nothing else is wrong. If the price matches neither total, it is an `ORDER_TOTAL` violation. Tax lines prove nothing while any province has its own tax zone, because Shopper computes them from the country's zone. Order placement is unchanged. | `tests/Feature/QaRegression/ReconcileOrderTotalTest.php` runs the real script on its own SQLite file (2) | Before: 0 of 2. The reviewer's 0.1% order (Rp 19.010) was flagged, the same order Rp 10 short passed, and an order with tax but no lines was flagged. After: 2 of 2. On `oceanmall_candidate` all 22 orders get a proven mode (20 inclusive, 2 exclusive), with 0 violations and 0 ambiguous (`round-2/reconcile-before.txt`, `round-2/reconcile-candidate.txt`). |

Side effects of `EndRevokedSession`: a session of a deleted account also ends. A remember-me cookie
that no longer resolves, for example after a sign-out elsewhere cycled its token, is expired instead
of being sent forever. It adds no query to the common path. It reuses the guard's own lookup, and
only a pending `login.id` costs one lookup.

### Verification (round 2)

- PHPUnit on SQLite, the full suite: 1623 passed, 0 failed
  ([round-2/phpunit-sqlite.txt](final-fixes/round-2/phpunit-sqlite.txt)). The SQLite pin in
  `ReconcileOrderTotalTest` came after this run, and that file passed again on its own afterwards.
- PHPUnit on PostgreSQL 17, the four round-2 test files, with `DB_CONNECTION=pgsql` and database
  `oceanmall_candidate_phpunit`: 29 passed. The SQLite-only pragma test skips in the same setup
  ([round-2/phpunit-postgresql-touched.txt](final-fixes/round-2/phpunit-postgresql-touched.txt)).
  `ReconcileOrderTotalTest` pins its own SQLite file, because the script under test reads it.
- `scripts/qa/reconcile.php` against `oceanmall_candidate` (pgsql, read-only): 22 orders, 0
  violations, 0 ambiguous, exit 0.
- Round 2 changes no frontend file, so `npm run lint:check` and `npm run build` were not rerun.
- Pint passes on every touched file except `FortifyServiceProvider.php`, which already failed at
  `66166c3` for the same pre-existing fixers. Its formatting was left alone.

### Open after round 2

- **Unsuspend (owner decision, narrowed).** A session or remember-me cookie presented while the
  account is suspended or anonymized is ended for good. Its session is destroyed in the store, and
  the browser is told to drop the cookie. Two things still sign in again after an unsuspend. One is
  a session that was not used during the suspension (Redis or file, idle for less than
  `SESSION_LIFETIME`). The other is a remember-me cookie that was not presented, or a copy kept
  outside the browser, because `remember_token` is not cycled at suspension. Closing both needs a
  per-account session version and a remember-token cycle at revocation.
- **A token from a login racing the revocation.** It is refused while the account is revoked and
  works again after an unsuspend. Issuance is not serialized with revocation, so this falls under
  the same owner decision.
- **`*@anonymized.local` (#4).** Shopper's customer-create form accepts such an address, and that
  account then cannot sign in. Only an explicit anonymization marker, such as a column set by the
  anonymize action, would remove this.
- **Reconcile evidence.** Tax lines are trusted when no province tax zone exists now. An order
  placed under a province zone that was later deleted is judged by its country zone's mode. An
  order with tax but no tax lines stays ambiguous until order placement records the mode.
- **/cpanel routes** use Shopper's own middleware stack, not the web group, so they do not run
  `EndRevokedSession`. The provider still refuses the account there. Its session ends on the next
  web-group request (storefront or Livewire). The panel reads no storefront cart.
- D-L3-011 is still untouched.
