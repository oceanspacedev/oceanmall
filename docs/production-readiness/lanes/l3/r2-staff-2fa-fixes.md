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

# Round 3: staff two-factor state model (review `l3-r3-w3`)

Written before the round-3 fixes, from the code at `63787f2`.

## Facts the decision reads

For a staff member U on the shared `web` guard:

- `holds`: U has a store secret, or a confirmed Fortify secret (`StaffTwoFactor::holds`).
- `passed`: the session's `cpanel.two_factor_passed` is U's id.
- `enrolling`: the session's `cpanel.two_factor_enrolment` is U's id and U has a store secret.
- `require`: `shopper.auth.require_two_factor` (on in production). `2fa_enabled`: Shopper's own code
  step at `/cpanel/login` (on in production).
- Shopper's marker `shopper.auth.user`: set by Shopper's sign-in, its "enable" button and its
  password reset; removed by Shopper's listener on every `Login` event, storefront included.

## States

| State | holds | passed | enrolling | /cpanel answer |
|---|---|---|---|---|
| password only, no factor | no | no | no | whole panel; with `require` only the profile page and its own components |
| factor held, not passed | yes | no | no | code screen; any code of either secret or a recovery code |
| enrolling a store secret | yes | no | yes | code screen with the QR; only a code from the new secret |
| passed this session | yes | yes | no | whole panel |
| factor removed | no | stale | no | as "password only, no factor" |

## Who moves the session between states (at `63787f2`)

| Transition | Component |
|---|---|
| sign in, password | Fortify (`/login`) or Shopper `Login` (`/cpanel/login`) |
| → passed, at sign-in | Fortify challenge (listener in `FortifyServiceProvider`); Shopper's code step (`CpanelStaffLoginResponse`) |
| not passed → passed | `StaffTwoFactorChallengeController::store` |
| → enrolling | app `TwoFactor::enableTwoFactorAuthentication` (`markEnrolment`) |
| → factor removed | own "disable" (`StaffTwoFactor::clear`) or an operator clearing the columns |

On each request the answer comes from, in this order: Shopper `Authenticate` (identity, and with
`2fa_enabled` it signs out a store-secret holder whose session lacks Shopper's marker) →
`DispatchShopperForStaffOnly` → `EnsureStaffHasTwoFactor` (staff only, then the factor) → Shopper
`Dashboard` (store initialized?) → the page. Fortify's factor routes go through
`EnsureStaffHasTwoFactor` in the `web` group. `/settings/security` reaches `SecurityController::edit`,
whose Fortify state cleanup can delete an unconfirmed Fortify secret, with no factor check.

## What the four failing cases share

`EnsureStaffHasTwoFactor` is meant to be the one owner of "may this staff session use a factor-
protected surface", yet three other components decide part of it, and one transition is missing:

1. Shopper `Authenticate` decides the factor from its own marker, before the owner runs. A storefront
   sign-in removes the marker, so a store-secret holder is signed out instead of asked for the code
   (case 1). The same happens after a passed Fortify challenge for an account that holds both
   secrets: Fortify fires the code event (marker written) before the `Login` event (marker removed).
2. Shopper `Dashboard` decides "initialize first" after the owner decided "set up the factor first",
   so the profile page sends a new store's administrator to a wizard the owner refuses (case 2).
3. Fortify's state cleanup on `/settings/security` writes factor state on a route the owner does not
   cover (case 4).
4. `markEnrolment` adds `enrolling` without removing `passed`, so a session can be both (case 3).

Fix shape: one owner. Shopper `Authenticate` checks identity only and the app stops copying its
marker; for staff who must still set up a factor, `Dashboard` lets the profile page open before
initialization and the owner keeps the wizard until the factor is set up; `/settings/security` is a
factor page to the owner; starting enrolment ends `passed`.
