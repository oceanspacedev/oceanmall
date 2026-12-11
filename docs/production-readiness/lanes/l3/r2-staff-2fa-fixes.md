# L3 round 2: staff two-factor and order-file fixes (2026-12-11)

Fixes the findings of review `l2l3-r2` (L3: `16dbb4d`, `1c6d642`, `bbf73ce`) and two findings
from review `l5b-w3` checked against this branch. Guarantee restored: staff who hold a second
factor (store secret or Fortify factor) must enter a code in this session before any /cpanel
page or Livewire action, whichever sign-in page they used, and a password-only session cannot
create, replace, confirm or read a factor.

| Commit | Finding | Change | Regression test |
|---|---|---|---|
| `39e47b5` | `16dbb4d` probes A, A2 | `EnsureStaffHasTwoFactor` answers 403 on Fortify's factor routes (`two-factor.enable`, `confirm`, `disable`, `qr-code`, `secret-key`, `recovery-codes`, `regenerate-recovery-codes`) for staff who hold a factor and have not passed it. Confirming a factor no longer counts as passed. | `tests/Feature/Security/StaffTwoFactorFactorRoutesTest.php` |
| `772af14` | `1c6d642` probe B | While a store secret is being set up, the challenge accepts only a time-based code from that secret. | `StaffTwoFactorEnrolmentConfirmTest::test_a_recovery_code_does_not_finish_enrolment` |
| `bc41e9a` | `bbf73ce` nit | Shopper's save and the cleaned tax values are written in one transaction; the setting cache is cleared after commit. | `GeneralSettingsPrefixTest::test_a_save_that_fails_part_way_leaves_the_previous_prefix` |
| `710306d` | `l5b-w3`: `/cpanel/forbidden` 200 | `DispatchShopperForStaffOnly` (every Shopper route) runs the two-factor check; Shopper assets stay open. | `tests/Feature/Security/StaffTwoFactorCpanelRoutesTest.php` (sweeps every parameter-free GET under /cpanel) |
| `b66f361` | `l5b-w3`: order files | Payment proofs and return evidence need the invoice's rule (administrator or `read_orders`), not `edit_orders` alone. | `tests/Feature/Cpanel/StaffOrderFilePermissionTest.php` |

Each new test fails with its fix reverted. The reviewer's probes on the fixed head: A and A2 stop
at `two-factor.enable` 403, B ends at `/cpanel/dashboard` 302.

## Checks

PHPUnit at `b66f361` with `SHIPPING_COMBINE_ZONE_OPTIONS=false SHIPPING_FALLBACK_TO_ZONE_OPTIONS=false`:

- SQLite: 1490 tests, 1490 passed.
- PostgreSQL 17 (`l3_fix_phpunit`): 1490 tests, 1474 passed, 5 failed, 10 errors, 1 skipped. The
  same 15 tests at base `fdb3c0c`: 14 fail identically (`data->>` on TEXT, varchar(32) order
  number, JSON key order; fixed in another lane). The 15th,
  `Iteration11AdversarialRemediationTest::test_bug_2_…`, passed at base and passes 6 of 6 times
  alone at `b66f361`: the known unordered-shipments flake. None of these commits touch shipping.

By hand on :8130 (throwaway administrator with a store secret, removed afterwards):
storefront `/login` with the password, then `/cpanel/dashboard` 302 to the challenge,
`two-factor.enable` 403, store code 302 to the dashboard, dashboard 200. `/cpanel/login`
(Livewire) with the password, dashboard 302 to the challenge, store code, dashboard 200.
`/cpanel/forbidden`, `/cpanel/initialize` and `/cpanel/login` 302 to the challenge before the code.
The server's `SHOPPER_*` 2FA switch was off, so Shopper's own sign-in code step was not exercised
by hand; PHPUnit covers it.

## Open for the owner

- D-L3-009: should existing store secrets be reset or given a confirmed date (staff who enabled
  before `1c6d642` may never have scanned)?
- D-L3-009: should all sessions be signed out on deploy (sessions already marked passed stay valid)?
- D-L3-009: if the session ends mid-setup, the QR is not shown again; signing out and back in with
  a recovery code shown on screen still finishes setup without a scan.
- A store-secret holder signed in on the storefront who opens Settings > Security gets a plain 403
  page from Fortify's routes until they pass the /cpanel challenge.
- The proof queue (`browse_orders`) and approval (`orders.mark_paid`) do not imply `read_orders`,
  so a reviewer without it cannot open the proof they approve.
