# Round-two re-review: 66166c3..0ebd820

**CHANGES NEEDED.** The original storefront-session, Fortify challenge, bearer-token, and zero-tax examples now behave correctly. Two release claims are still stronger than the implementation: a rejected Shopper panel login can leave customer cart state in a guest session, and reconciliation can report a correctly priced provincial order as mispriced.

## High: D-FV-002 #2 / panel residual - CHANGES NEEDED

The provider correctly rejects an already-established revoked identity. It is not consulted when Shopper authenticates a *new* panel login. This distinction matters even for non-staff customers. The statement that the panel reads no storefront cart (`docs/production-readiness/integration/final-fixes.md:105-107`) overlooks the application's own login listener.

- Source-traced failure case: a suspended customer has an open cart; the panel refuses a credential login, but the refused request can leave that customer's cart selected in what is now a guest session. No panel access or unsuspension is required. An anonymized customer would also need the replacement email and valid credentials.
- `vendor/shopper/framework/src/Livewire/Pages/Auth/Login.php:149-162,218-225` queries the model directly, authenticates it, and only then resolves the application's login response. `app/Providers/AppServiceProvider.php:250-257` selects or merges the customer's storefront cart during `Login`. `app/Http/Responses/CpanelStaffLoginResponse.php:66-84` logs the refused user out but does not invalidate the session. Laravel logout removes guard credentials, not arbitrary session data. `EndRevokedSession.php:42-50` therefore no longer sees a named identity, while `CartSessionManager::current()` and the public cart controller still trust the cart reference. A panel recovery-code challenge also validates the account too late to prevent factor consumption.
- This panel ordering predates round two; it is a **remaining path to the original cart finding**, not evidence the new middleware grants dashboard access. It is not covered by accepting dormant sessions after unsuspend. The original file/database cart read and update regressions themselves pass.
- Smallest complete fix: apply the revoked-account predicate in Shopper's credential validation **before** challenging, consuming a code, or calling `login`, including challenge submissions. Use an app-owned login implementation or a maintained vendor patch (this component is final). Invalidating the session only in the refusal response does not undo a cart merge or recovery-code replacement. For existing guest sessions, also refuse a customer-owned cart if its owner does not match the current identity. A useful regression contract is: rejected panel authentication emits no `Login`, consumes no factor, and leaves no customer-owned cart in guest state.

## Medium: reconciliation - CHANGES NEEDED

`scripts/qa/reconcile.php:159-177` distrusts the *mode* when a province zone exists, but still trusts `orders.tax_amount` as the amount checkout could have added. Shopper independently recomputes that field from the country alone; `app/Actions/CreateOrder.php:137-149` keeps its result on an undiscounted order. An incorrect stored tax breakdown is distinct from an incorrect charged price.

I ran an isolated SQLite fixture through the actual cart calculator and Shopper's `CreateOrderFromCartAction`, then added a zero-cost shipment and ran the real checker. One Rp100,000 item, no discount, country exclusive 10%, matching province exclusive 5%:

```text
checkout price: 105000    checkout tax: 5000    stored order tax: 10000
ORDER_TOTAL: price 105000 is neither ... 100000 nor ... 110000
exit 1
```

The submitted price matches checkout exactly. The province still existed: this is **not** the documented deleted-zone limitation. With no country tax but a positive provincial rate the `$tax === 0` branch can even declare an unsupported untaxed mode. Smallest safe checker fix: if the checkout tax amount itself is unknown, return `AMBIGUOUS` instead of treating those two numbers as exhaustive. For strict checking of future orders, persist the checkout mode and amount actually added with the order, and compare against that single result. If desired, flag country/province tax-breakdown drift separately.

**ACCEPT** the original rounding repair: the Rp10,000 / 0.1% example returns AMBIGUOUS for either plausible price, not success; matching neither is a violation when the tax amount is reliable. A proven inclusive order charged twice remains a violation. Ambiguity alone exits 2; a violation takes precedence (1). The check still scopes total arithmetic to orders with shipment rows. No order-placement code changed in round two.

## Other item verdicts

- **D-FV-002 #1 - ACCEPT for access and token validity.** Ordinary suspended and anonymized web/API credential cases and both late-created bearer-token cases pass. The Sanctum predicate preserves framework expiry/provider validity; the optional API auth path does not silently convert an invalid bearer into a guest. **Low, CHANGES NEEDED to the message claim:** suspension takes precedence when both flags are set. I verified a synthetic dual-flag user with valid credentials receives the web suspension message and API 403, not the generic failure. Shopper anonymization does not clear `suspended_at`. If anonymized accounts must always look like wrong credentials, check anonymization before suspension after verifying the password; otherwise document and test that precedence. Both paths refuse access.
- **D-FV-002 #3 - ACCEPT for the pending Fortify challenge.** Suspension/anonymization completed before challenge submission clears `login.id`, preserves the recovery code and emits no `Login`. A separate active-customer control completed the challenge and consumed the code. This is a request-boundary check, not serialization with a revocation occurring mid-request; Shopper's independent panel challenge is covered by the high finding.
- **D-FV-002 #4 - ACCEPT as a disclosed owner decision**, not a fixed defect. A hand-created `@anonymized.local` address is unusable. If the namespace is reserved, reject it in ordinary create/edit forms; a schema change is unnecessary just to prevent new mistakes.
- **D-FV-001 - ACCEPT.** Before an address the label follows the store convention. With an addressed 0% exclusive cart, tax is 0, the total remains Rp111,000, and the qualifier is empty. Positive inclusive/exclusive and no-zone cases pass. The helper uses the same shipping-country predicate as the cart tax pipeline; it does not change the calculation.
- **D-FV-003 - ACCEPT.** No round-two change. Override tests still pass.

## Middleware, regressions, and owner decisions

The router's resolved stack on home/cart, Fortify and `/livewire/update` is `StartSession -> ShareErrorsFromSession -> PreventRequestForgery -> EndRevokedSession`, then route auth where required, session-auth middleware, bindings, staff gates and Inertia. Livewire panel updates use this web stack and reapply the original page's persistent authorization; the panel *page* routes use Shopper's stack. App-defined panel routes in the web group are not exempt. The token API uses its own stack without `StartSession`.

A deleted/missing-user control rotated the session and removed its old state. Database/file tests cover working remember-only authentication, refusal during suspension, an expired recaller in the response, and a session destroyed on a qualifying request that stays unusable after reinstatement. A stale, unresolvable recaller with no signed-in identity invalidates the whole guest session, not just the cookie; any cart in that session is also forgotten.

- **ACCEPT with owner decision:** dormant server-side sessions, saved copies of remember cookies, and tokens issued across a revocation race can authenticate after reinstatement. That is a temporary suspension policy, not permanent device sign-out. For compromise response, rotate credentials/version sessions and revoke late-issued tokens before restoring access.
- **Correct the wording on "presented":** a request rejected by CSRF (419) before this middleware, or a Shopper-only page request, does not perform the cleanup. This is not a 419 bypass; a control with actual CSRF enforcement returned 419 for a mismatched token and let a matching token reach form validation. The server-store destruction claim applies to server-backed sessions, not a retained copy of a client-side cookie-driver session.
- **Panel residual: not acceptable as stated** because of fresh-login side effects described above. **Reconcile residual: incomplete** because the stored amount, not just mode or missing lines, can differ while the province zone still exists. An owner can accept incomplete historical evidence, but the checker must distinguish inconclusive evidence from a proven price error.

Independent SQLite `GET /` query counts on a fresh test app/fixture per measurement (same route and response, only the new middleware toggled; session identity stored normally, not `actingAs`):

| Request | Without | With | User-table reads without/with |
|---|---:|---:|---:|
| Guest | 32 | 32 | 0 / 0 |
| Signed-in active customer | 34 | 34 | 1 / 1 |
| Pending active Fortify challenge | 32 | 33 | 0 / 1 |

No common-path query increase. Regression runs included normal login, remember-me, staff panel/2FA and persistent Livewire authorization, password confirmation/reset, customer API tokens, guest cart and login-required checkout, and cart restoration/merge. Web checkout does not allow anonymous placement by design.

## Verification

- PHP 8.4.28, `php -d memory_limit=1G vendor/bin/phpunit`: Auth, Security, Settings, touched tax/checker/allocation tests, panel Livewire and optional API auth: **123 passed / 925 assertions**. Customer API, storefront cart, keyless checkout and guest adoption: **45 passed / 473 assertions**.
- Temporary controls: **10 passed / 25 assertions**. Separate province-price assertion failed as reported; its isolated database and all temporary probes were removed. The panel finding is a source trace, not a live-account exercise.
- Did not rerun the full suite, PostgreSQL, Redis or a browser. No open PR returned for `qa/candidate`. Single leaf reviewer; no commits, tracked edits or delegates. The five untracked Wayfinder entries were present on arrival.

```text
$ git status --short
?? resources/js/actions/App/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.ts
?? resources/js/actions/App/Integrations/Csa/
?? resources/js/actions/Illuminate/Foundation/
?? resources/js/routes/cpanel/two-factor/
?? resources/js/routes/shopper/integrations/
$ git rev-parse --short HEAD
0ebd820
```
