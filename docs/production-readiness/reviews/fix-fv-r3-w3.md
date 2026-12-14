# Round 3: 0ebd820..dd8024e

**Overall: CHANGES NEEDED.** The normal panel form no longer signs in a refused account or consumes its recovery code. Guest-cart isolation and the province reconciliation change pass. I would not sign off the stronger claim that the panel has one effective credential boundary or that anonymized credentials fail indistinguishably.

## (a) Panel authentication - CHANGES NEEDED

1. **High, conditional: the hook and the credential verifier disagree on the type of a password.** `app/Livewire/Shopper/RefusePanelLoginEarly.php:63-73` treats non-string input as "nothing to refuse," not as invalid. In the pinned dependencies, Filament's non-numeric TextInput installs `textualState`, which explicitly permits integers and floats (`vendor/filament/forms/src/Components/TextInput.php:76-81`, `Concerns/CanBeValidated.php:473-482`). Shopper passes the validated value to the hasher without enforcing `string` (`vendor/shopper/framework/src/Livewire/Pages/Auth/Login.php:149-161`). Laravel's `AbstractHasher::check()` calls `password_verify` from a coercive PHP file. These are different acceptance rules **today**, not just a future rename. The case requires a stored credential matching the coerced value; Shopper's customer-create form requires confirmation but not the storefront's production complexity policy (`vendor/shopper/framework/src/Livewire/Pages/Customers/Create.php:93-110`). On that path the late response still refuses panel access, but is too late to undo the `Login` listener or a completed factor. The next guest request's cart cleanup is not a rollback of a merge. This is a source finding, not an observed dashboard or customer-data disclosure.
2. **Medium, measured: an anonymized account's correct and incorrect passwords have distinct costs.** In an isolated SQLite Livewire test I used the same synthetic anonymized user, bcrypt cost 11, and counted calls through the real hasher. Both outcomes gave the same `data.email` message and left the session guest. Correct: **one check, 89-90 ms**. Incorrect: **two checks, 176-188 ms**. Once the hook itself was limited, both outcomes took **zero checks, 1.9 ms**. These are local timings, not a network benchmark; the unequal number of hashes is deterministic. Lines 69-73 return early only on a password match; otherwise Shopper verifies it again. Also, only the matching refusal resets challenge state (lines 56-59). Suspended-only accounts explicitly disclose suspension for correct credentials and give generic failure for wrong ones; that is the tested product contract, not password indistinguishability for every revoked account.
3. **Medium: the two rate limiters are not interchangeable.** `RefusePanelLoginEarly.php:39-54` spends the outer budget before form validation; Shopper spends its own budget only after validation and only if execution reaches it (`Login.php:105-120`). A refused or incomplete first attempt can start only the outer window. After its expiry the inner window can still be live: a valid staff request can encounter Shopper's throttled result even though the hook is admitting requests, and early refusals do not observe that inner lockout. This contradicts "always pauses first" in `docs/production-readiness/integration/final-fixes.md:169-170`. Also, the new check and increment are separate cache calls, not an atomic reservation of one of five slots (`vendor/laravel/framework/src/Illuminate/Cache/RateLimiter.php:124-146`). Five sequential attempts and a paused sixth are covered; an exact five under concurrency is not established. I did not load-test a service.

**Smallest complete repair:** apply the refusal to the already validated user inside Shopper's password step, immediately after its single password check and before the challenge or `loginUser`. A narrow maintained vendor patch fits this final component. Enforce a string password at the validation boundary; remove the duplicate lookup, hash and limiter. For a strict concurrent five-attempt contract, reserve a slot atomically in the one limiter before credential work. Keep the late response and guest ownership check as backstops. Regression contracts: malformed credentials fail closed, anonymized refusals do equivalent hash work and leave equivalent component state, a single throttle governs both factor steps, and allowed staff still complete the real flow.

**What passed:** the real `/cpanel` form tests cover suspended, anonymized and ordinary non-staff customers, no `Login`, and no cart in the ensuing guest request. Suspension between the password step and the recovery challenge preserves the code. Active staff reach the dashboard; with production 2FA switches the panel asks for the store code once. These ordinary paths close the original round-two reproduction.

## (b) Guest cart - ACCEPT

`app/Http/Middleware/EndRevokedSession.php:57-63` looks up the session's cart by primary key only for a guest with a cart reference. A cart with `customer_id = null` survives. A successful web login merges or adopts the cart during `Login`; the next authenticated request skips the guest check. Fortify logout already invalidates the session. If a different sign-out leaves a customer cart reference behind, the middleware invalidates the stale session, not the cart row. The customer can restore the saved cart on login.

Mobile login adopts the token-addressed guest cart into the customer; issuing a bearer token does not sign the browser into the web guard. An independently anonymous browser must not retain that customer's cart. When the request actually is signed in under the default guard, the predicate uses that same identity. I reran the seven mixed web/API tier regressions plus `CartUnpublishedProductTest`, and the guest adoption and web restoration/merge suites. All passed. Existing stale-recaller invalidation is separate from the new cart predicate.

Cost: one additional primary-key `exists` for a guest with a cart reference, including a stale reference; none for a guest without one or an authenticated customer. Committed `round-3/query-count.txt` measurements on `/`: 29 to 30, 27 to 27, and 31 to 31 respectively. I traced the query but did not independently repeat the counts.

## (c) Anonymized-first messages - ACCEPT for messages

With both flags set, the actual entry-point tests give `auth.failed` on the web, generic 422 on the API, and Shopper's generic failure on the panel. Web and API check anonymization before password and suspension; the panel refusal predicate also gives anonymization precedence (`app/Providers/FortifyServiceProvider.php:73-87`, `app/Http/Controllers/Api/V1/AuthController.php:86-100`, `app/Http/Responses/CpanelStaffLoginResponse.php:72-79`). No token or authenticated session is issued in those tests. Equal panel messages do not resolve (a)'s timing finding.

## (d) Province reconciliation - ACCEPT

`scripts/qa/reconcile.php:159-185` checks the floor before reporting ambiguity. With a current province zone and a shipment, Rp105,000 on a Rp100,000 floor is `AMBIGUOUS` both with stored country tax Rp10,000 and with stored tax zero. Rp99,000 is `ORDER_TOTAL`. Even an exact floor or a very large positive difference cannot yield a clean total check in the province branch. Ambiguity alone exits 2; any violation wins with exit 1. The strict non-province and rounding cases also pass. As before, this arithmetic check does not cover orders without shipment rows. No order-writing code changed.

## (e) Residuals and release - CHANGES NEEDED for the panel claims

The CSRF/Shopper stack limits, dormant sessions, retained cookie copies, token issuance racing revocation, the reserved email suffix, the deleted-province historical limitation and global province ambiguity are disclosed. They are owner decisions, not evidence of new cart or reconciliation regressions. The API tax-display residual D-L3-011 is outside this diff. The panel docs should distinguish the ordinary form guarantee from concurrent revocation (cleanup cannot unspend a recovery code or undo a cart merge), current form-type drift, hash-work differences and independent throttle windows. Accepting the previously listed owner decisions alone does not close (a).

## Verification

- PHP 8.4.28, SQLite, `php -d memory_limit=1G vendor/bin/phpunit`: 65 passed / 668 assertions across the two revoked-account suites, staff 2FA, cpanel Livewire/customer restriction, reconcile, guest adoption, web sign-in cart and unpublished cart; an additional seven former web/API regressions passed / 248 assertions.
- Separate synthetic hash-work control: 1 passed / 24 assertions; temporary file removed. No live credentials or external services exercised. No new full-suite, Redis, browser, PostgreSQL, or concurrency run. No open PR for `qa/candidate`. Single leaf reviewer, no commits or tracked edits. The five untracked Wayfinder entries were already present.

```text
$ git status --short
?? resources/js/actions/App/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.ts
?? resources/js/actions/App/Integrations/Csa/
?? resources/js/actions/Illuminate/Foundation/
?? resources/js/routes/cpanel/two-factor/
?? resources/js/routes/shopper/integrations/
$ git rev-parse --short HEAD
dd8024e
```
