# Independent review: a7d31df..66166c3

## D-FV-002 - CHANGES NEEDED

The new provider denies session and remember-cookie authentication on protected web routes while the account is revoked. That is not equivalent to ending the session, and Sanctum bearer authentication does not use this provider.

1. **High: an anonymized account can still obtain a usable mobile token.** `app/Auth/ActiveAccountUserProvider.php:22-34` checks only session ID and recaller lookups. Shopper's customer anonymize action changes the email but not the password (`vendor/shopper/framework/src/Livewire/Pages/Customers/Show.php:67-77`). For the anonymized address and otherwise valid credentials, `app/Http/Controllers/Api/V1/AuthController.php:86-99,254` checks suspension only and issues a token. The address is randomized, so knowing the *old* email alone is not sufficient. Sanctum loads the token owner by Eloquent relation, not `retrieveById` (`vendor/laravel/sanctum/src/Guard.php:43-56`). Existing tokens are deleted by the model event, but this replacement token can authenticate while the account is still anonymized. A login already in progress at suspension can also issue a token after deletion. Fix: reject `accessRevoked()` at credential login, preserve the suspended-account message, and check `accessRevoked()` alongside Sanctum's normal token validity. Serialize issuance with revocation if the late-created token must not survive reinstatement.
2. **High: the old non-database session retains access to the customer's cart and its address during revocation.** Returning null in `app/Auth/ActiveAccountUserProvider.php:24` neither invalidates the session nor forgets `shopper_cart`. `AuthenticateSession` skips a null user. `CartSessionManager::current()` uses just the session cart ID; the public cart controller returns that cart and permits changes without checking its owner (`routes/web.php:82-89`, `app/Http/Controllers/Shop/CartController.php:22-44`). For an open cart with an attached shipping address, `CartPipelineRunner::run()` loads `addresses.country`; the cart is serialized to Inertia, including address details. Anonymization deletes the user's address-book rows, not these separate cart-address rows. Even `SessionGuard::id()` falls back to the old session ID when `user()` returns null. Thus a redirect on `/account/orders` is not evidence that the same browser has only fresh guest state. Fix: after StartSession and before storefront/Shopper session consumers, invalidate a session whose stored login identity is revoked and expire its recaller. Keep the provider as the backstop. A permanent guarantee even for cookies never presented during suspension also needs a per-account credential generation or equivalent, and remember-token rotation.
3. **Medium: a pending Fortify challenge can complete after suspension.** `TwoFactorLoginRequest::challengedUser()` calls `getProvider()->getModel()` and then `Model::find()`, not the changed `retrieveById`. Its controller consumes a valid recovery code if used, fires the success event, and calls `login($user)`. The next protected request is denied, but the login and its effects (including the `Login` listener's cart merge in `app/Providers/AppServiceProvider.php:248-256`) already occurred. The password callback in `app/Providers/FortifyServiceProvider.php:80` also checks suspension only, so anonymized credentials do not get refused at that stage. Fix: gate password login and pending challenge resolution on active account state before consuming the factor or dispatching success events. Do not change credential retrieval globally; the password broker also uses it.
4. **Low: the suffix is an unenforced reserved namespace.** `app/Models/User.php:96-104` also marks a manually created `buyer@anonymized.local` as revoked, with null `suspended_at` and no anonymization action. The public production forms use DNS validation, but Shopper's customer-create form accepts a syntactically valid unique email (`vendor/shopper/framework/src/Livewire/Pages/Customers/Create.php:73-80`). Similar-looking external domains do not match; the predicate includes the `@`. If *all* addresses in this domain are reserved as specified, reject them at ordinary customer/staff creation and email-edit boundaries rather than silently creating an unusable web account. If existing legitimate internal addresses must remain usable, use an explicit anonymization marker instead.

The documented post-unsuspend session/recaller revival is real, but is **not the only residual**. No regression found for active remember-me, staff 2FA, password confirmation/reset, or password changes retaining the initiating API token. `loginUsingId` and `onceUsingId` both call `retrieveById`. Shopper's panel uses the web guard for the staff actor, but queries the customer subject directly (`Customers/Show.php:36-47`); the provider is not a global model scope and does not hide records from staff, policies, or queued model restoration. No application impersonation flow or private broadcasting channel registration was found.

## D-FV-001 - CHANGES NEEDED

**Medium: zero computed tax is confused with tax not yet computed.** `app/helpers.php:73-75` falls back to the country's product-price convention whenever tax is zero. An independent checkout test using the existing Jakarta fixture, an exclusive zone, and a valid 0% rate produced `taxTotal=0`, `total=111000`, and `totalTaxLabel="belum pajak"` *after* the address was accepted. The buyer is told tax is still to be added to an already final total. The same distinction matters for exempt lines or a fully discounted cart. Fix: fall back to the catalog convention only before there is a tax destination; after that, use the computed amount (no tax qualifier for zero).

The supplied positive inclusive/exclusive and no-zone examples pass, including the addressed totals. The product label stays a price convention; suppressing it without a country tax zone does not affect price calculation. The real `CartManager::calculate()` returns a `CartPipelineContext` object with public `taxTotal`; the edited object doubles mirror that access. No change to money calculation found.

## Reconciliation - CHANGES NEEDED

**Medium: valid exclusive orders are flagged when the two rounded amounts coincide.** `scripts/qa/reconcile.php:135-146` assumes a tax line proves exclusivity only if it differs from the inclusive formula. Example verified with PHP's actual rounding: one Rp10,000 item, 0.1% exclusive tax, no discount, Rp9,000 shipping. Both line formulas round to Rp10; checkout charges Rp19,010, but the checker expects Rp19,000. It would also miss a price short by exactly Rp10 on this order. Tax rates with this precision are accepted in the panel. The tax-line snapshot is not always evidence of the checkout mode: Shopper calculates order tax lines with country alone, whereas the cart calculation also uses province (`CreateOrderTaxLinesAction.php:32`, `CalculateTax.php:27-31`).

Fix: snapshot the checkout calculation's `taxInclusive` and actual tax added in existing order metadata when placing an order; use that evidence for the strict equality. For historical orders, use reliable independent evidence where available and report an ambiguous mode separately when it cannot be determined. Do not accept either total unconditionally: that would allow an inclusive order charged tax twice to pass. The existing strict inclusive arithmetic is preserved for ordinary, unambiguous same-zone examples.

## D-FV-003 - ACCEPT

`app/Http/Controllers/Cpanel/OverrideAllocationController.php:20-39` authorizes first, validates an optional string of at most 255 characters, and passes it to the transactional action. The action trims the reason and writes it with the actor and move in `allocation_override_logs`; blank/missing remains optional. The endpoint regression covers persistence and rejection of a 256-character reason. No change requested.

## Verification

- At `66166c3`, PHP 8.4.28, `php -d memory_limit=1G vendor/bin/phpunit`: touched checkout/rate/override/session tests plus the Auth directory: **80 passed, 533 assertions**. Additional security, staff 2FA, panel access, API, and settings tests: **64 passed, 439 assertions**.
- One additional SQLite checkout probe failed on the zero-tax label as described; the amount assertions passed. The temporary test was removed. Security findings above are source traces, not live-account exercises.
- Did not rerun Redis, PostgreSQL, browser readiness or the full suite. Checked the supplied branch evidence separately from the local runs. No PR was found for `qa/candidate`.
- Independent leaf review only. No tracked edits, commits, or new agents. The five existing untracked Wayfinder entries were present at the start and were left untouched. This report is intentionally in ignored private storage.

```text
$ git status --short
?? resources/js/actions/App/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.ts
?? resources/js/actions/App/Integrations/Csa/
?? resources/js/actions/Illuminate/Foundation/
?? resources/js/routes/cpanel/two-factor/
?? resources/js/routes/shopper/integrations/
$ git rev-parse --short HEAD
66166c3
```
