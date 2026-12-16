# Round 4 panel login: CHANGES NEEDED

The non-text credential fix and right/wrong hash-work fix close the specific round-3 failures. One new account-existence signal remains, distinct from Shopper's pre-existing timing difference. No ordinary active-staff or 2FA login regression found.

1. **Medium - a generic wrong-password response now has account-dependent public component state.** `app/Livewire/Shopper/RefusePanelLoginEarly.php:55-60,85-92` runs `resetChallenge()` for a refused account even on a wrong password. For an unknown email, Shopper throws the same generic error without that reset. On a fresh component, `twoFactorData` starts as `[]` and `mount()` fills only the login form. Resetting fills the factor form, including null state for its fields (`vendor/shopper/framework/src/Livewire/Pages/Auth/Login.php:42-53,85-102,135-141,149-159`; `vendor/filament/schemas/src/Concerns/HasState.php:470-489,587-592`). This state is public and dehydrated by Livewire, not merely a server-side difference. On the base, a wrong password for either address continued to Shopper without resetting the challenge. The new distinction does not require knowing the password or measuring elapsed time; it does not grant panel access. This finding is from source comparison, not a network test.

   **Smallest fix:** use the same challenge cleanup for all generic credential failures, including Shopper's missing-user and wrong-password branch. Calling `resetChallenge()` there before its existing generic validation failure is a narrow vendor patch for the valid-form case. Keep form validation consistent too: do not return an account-specific credential result before checking required fields. A regression assertion should compare the error bag and public factor state for refused, unknown and active-staff wrong-password outcomes on fresh forms and after a pending challenge. This does not require changing the intentional correct-password messages.

2. **Low - the concurrent-revocation note overstates the late check.** `docs/production-readiness/integration/final-fixes.md:175-178` says revocation between the hook and sign-in is refused by the late response. That is true if the user object reflects the change. Shopper loads the user before password verification; `SessionGuard::login()` installs that object, and `SessionGuard::user()` returns it without reloading (`Login.php:149-161,218-225`; `vendor/laravel/framework/src/Illuminate/Auth/SessionGuard.php:162-177,552-582`). Suspension committed after the last user read can therefore also produce a success redirect for this request. A subsequent request reloads the identity through the active provider; that is not a rollback of a Login listener or spent code. **Smallest fix:** correct the note. The race is acceptable with informed owner sign-off, not a guarantee of same-request denial.

## Checks requested

- **Input types:** an isolated SQLite/Livewire test exercised int, float, bool and array in each credential field, for active and suspended staff: 16 cases, all generic failures, all guest, no `Login`. Null alone defers to Shopper's required validation. The shipped email/password controls are text-valued and have no numeric binding; digits typed into a password field remain a string.
- **2FA, recovery and remember:** both forms submit `authenticate`. Every submission checks the current credentials before any factor or login action; the encrypted, locked `challengedUserId` is compared to the newly validated user's ID. The remember flag is consumed only inside the admitted login path. For an already refused account on these form paths, neither a retained challenge nor remember-me signs it in or spends a recovery code. The suspended-between-submissions recovery regression passed.
- **Same refused account, right vs wrong:** one user-by-email query and one `Hash::check` in both cases; same challenge reset and error key. This applies to suspended-only, anonymized (including both flags), and ordinary non-staff. Anonymized messages match; suspended-only and non-staff intentionally return different text on a correct password. Role/permission queries for the non-staff decision are independent of password correctness. The committed test counts email lookups, not hash calls; the hash count follows from the single return at line 92 and the early return before Shopper.
- **Unknown email timing:** zero hashes, since `Login.php:155` short-circuits when no user exists; one hash for a refused account. That timing distinction already existed in Shopper. The current unknown-email path performs two email lookups (hook plus Shopper). Do not conflate timing with finding 1, which is new for wrong passwords.
- **Throttling:** the sixth sequential attempt is paused. Independent windows can leave Shopper throttled after the hook reopens, and the outer check and hit do not reserve five slots atomically. These are acceptable with owner sign-off on best-effort throttling. Under a simultaneous burst the overshoot is not necessarily limited to one. No load or concurrency test was performed.

## Verification

PHP 8.4.28: `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/Security tests/Feature/Auth tests/Feature/Cpanel` passed **200 tests / 1,380 assertions**, including active-admin login, staff 2FA and panel throttling. The additional input-contract test passed **1 test / 80 assertions** and was removed. `git diff dd8024e..e0deda6 --check` passed. Single leaf reviewer; no commits, tracked edits, live-service or browser tests. No open PR found for `qa/candidate`. The five untracked entries below predate the review.

```text
$ git status --short
?? resources/js/actions/App/Http/Controllers/Cpanel/StaffTwoFactorChallengeController.ts
?? resources/js/actions/App/Integrations/Csa/
?? resources/js/actions/Illuminate/Foundation/
?? resources/js/routes/cpanel/two-factor/
?? resources/js/routes/shopper/integrations/
$ git rev-parse --short HEAD
e0deda6
```
