# Review of lane L5B access fixes (wave 3, task 4)

Reviewer: Grok 4.7 (`cursor/grok-4.7`, reasoning_effort high), 2026-12-11. Implementer: Claude Opus 5.5.
Worktree `oceanmall-qa-lanes/l5-security`, head `d510d02`. Tracked files left as found; two new
untracked Wayfinder outputs appeared (`resources/js/actions/.../StaffTwoFactorChallengeController.ts`,
`resources/js/routes/cpanel/two-factor/`), generated build output, harmless.

With the fixes 23 security tests pass; with the eight source files at `ee2e8d7`, 13 fail and the 10
controls pass.

| Commit | Defect | Verdict on L5 | On qa/l3-admin-catalog `bc41e9a` |
|---|---|---|---|
| `8e186f9` | D-L5-2 Livewire replay | ACCEPT | holds |
| `991e6a7` | D-L5-1 staff 2FA everywhere | CHANGES NEEDED | Livewire half holds; GET `/cpanel/forbidden` still unguarded |
| `974a2f6` | D-L5-3 invoice permission | CHANGES NEEDED | holds, tighter (admin or `read_orders`) |
| `80912af` | D-L5-4 no cost in customer payloads | ACCEPT | holds |
| `fde47a1` | D-L5-5 Secure cookies | ACCEPT | holds |
| `c2d2730` | D-L5-6 security headers | ACCEPT | holds |
| `32f3c99` | D-L5-7 reset-link answers alike | ACCEPT | holds |

## 991e6a7: CHANGES NEEDED

`EnsureStaffHasTwoFactor` is attached only to Shopper's main group (`config/shopper/routes.php`
18-20, merged at `vendor/shopper/framework/routes/web.php` 73). `/cpanel/forbidden` is registered
beside it (line 67). Administrator with `store_two_factor_secret`, no `cpanel.two_factor_passed`:
GET dashboard, order page, invoice → 302 to challenge; GET `/cpanel/forbidden` → 200 full shell;
POST `/livewire/update` on that page's `slide-over-panel` calling
`openPanel('shopper-slide-overs.abandoned-cart-detail', {cart: <id>})` → 200 with the customer's
e-mail (`AbandonedCartDetail.php` 23-33). Fix: run the check on every `/cpanel` path except
`shopper.asset`; treat a Livewire snapshot whose `memo.path` is under cpanel as a cpanel request.
On L3 `bc41e9a` the Livewire part is closed (`EnsureStaffHasTwoFactor.php` 83-86, 145-146); the GET
shell is not.

## 974a2f6: CHANGES NEEDED

`OrderInvoiceController.php` 42-45 allows `edit_orders` without `read_orders`; a manager with only
`edit_orders` gets the invoice (200: name, street, city, line prices) while the order page refuses.
Fix: admin or `read_orders`. Already so on L3 (lines 43-46). `OrderFileController` still allows
`edit_orders` (pre-existing, copied rule).

## Accepted

- `8e186f9`: middleware throws 403 instead of returning it, since Livewire's persistent middleware
  only aborts on redirect (`DispatchShopperForStaffOnly.php` 29-30). Customer and demoted replays
  200 → 403.
- `80912af`: `Account\OrderController::forCustomer` 37-47 hides unit cost and settlement fields; API
  payloads are explicit and exclude them.
- `fde47a1`: `config/session.php` 173 defaults `secure` from `APP_URL` scheme; http sign-in works on :8150.
- `c2d2730`: `SecurityHeaders` global (`bootstrap/app.php` 34), headers present on login, cpanel
  login, payment return, API, redirects.
- `32f3c99`: reset-link known, unknown and throttled answer alike; a real account gets one mail.
  `/cpanel/password/reset` is open item D-L5-9.

## Hub action

L5B reaches the candidate only through `qa/l3-admin-catalog`, so both open points went to the
running L3 fix round (steer at 22:55 WIB): guard every /cpanel path, and make `OrderFileController`
match the invoice rule.
