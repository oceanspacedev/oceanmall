# L5 security (part B): authorization and access boundaries

Scope: who can reach what, on the running app at http://127.0.0.1:8150 (SQLite). Part A
(dependency advisories) belongs to lane L5A. Line numbers are at the tip of `qa/l5-security`.

## Surfaces and their guards

| Surface | Entry | Guard |
|---|---|---|
| Storefront and account (Inertia) | `routes/web.php`, `routes/settings.php` | `web` group, `auth` + `verified` on `account/*` and checkout; each controller checks `order->customer_id === auth()->id()` (for example `Account/OrderActionController.php:92`) |
| Customer API | `routes/api.php` | `auth:sanctum`; orders resolved through `ownedOrder()` (`Api/V1/OrderController.php`), addresses through `$user->addresses()` (`Api/V1/AddressController.php:189`); `verified` on order actions, checkout writes and reviews |
| Carts | `CartController` (web, api) | lines found inside the caller's own cart: `vendor/shopper/cart/src/CartManager.php:83`; guest carts keyed by a client UUID (`X-Cart-Token`) |
| /cpanel (Shopper, Filament/Livewire) | Shopper's own route stack | `DispatchShopperForStaffOnly` (bound over Shopper's `DispatchShopper`), Shopper `Dashboard` (`canAccessDashboard`), per-page `authorize('browse_*'/'read_*')`, `EnsureStaffHasTwoFactor` (`config/shopper/routes.php`) |
| Staff routes outside Shopper | `routes/web.php` (invoice, packing slip, labels, pick list, finance export, proof and evidence files, override allocation) | `web` group: `EnsureCpanelIsStaffOnly` (`bootstrap/app.php:52`) and, since D-L5-1, `EnsureStaffHasTwoFactor` (`:54`); each controller asks a Gate or permission |
| Livewire updates (`/livewire/update`) | snapshot replay | persistent middleware: Shopper `Authenticate`, `DispatchShopper`, `Dashboard`; app adds `Dashboard` and `EnsureStaffHasTwoFactor` (`AppServiceProvider.php:171`). Livewire honours only exceptions and redirects from these |
| Webhooks | `webhooks/*`, CSRF-exempt (`bootstrap/app.php:38`) | Komerce payment: HMAC of the raw body (`KomerceCallbackSignature.php:21`), then a read-back of the payment; Delivery and QRISLY: unsigned by contract, read-back before any change; switched-off products answer 200 `disabled` (`AcknowledgeDisabledWebhook.php:38`); Stripe 404 when off |
| Private files | `local` disk, `serve => true` (`config/filesystems.php:36`) | `/storage/{path}` needs a temporary-URL signature; proofs and evidence stream through ownership-checked controllers |

## Roles

- `administrator`: everything (Gates in `AppServiceProvider.php:359` start with `isAdmin()`).
- `manager`: staff (`EnsureCpanelIsStaffOnly::userIsStaff`), seeded with no permission; reaches pages only as permissions are granted.
- Any user holding `access_dashboard` is staff too. `user`: storefront customer. Suspended accounts are not staff and cannot log in.

## Sign-in rules (owner policy, tested not changed)

- Web login: Fortify, 5 a minute per e-mail and IP in production, 60 in local/testing (`FortifyServiceProvider.php:134`).
- API login: 10 a minute per IP (`AppServiceProvider.php:313`); a two-step account needs a code, 5 wrong codes per account pause it 10 minutes (`AuthController.php:73`); one device per account (`:148`).
- Tokens: expire after 90 days (`config/sanctum.php:57`); any password change deletes them (`User.php:56`), the API change keeps the caller's.
- Staff second factor: required in production (`shopper.auth.require_two_factor`); since D-L5-1 it must be passed in the session (`App\Support\StaffTwoFactor`, `/cpanel/two-factor-challenge`).

## Inputs and outputs

- Uploads: `mimes:jpg,jpeg,png,webp,pdf`, 5 MB, stored under a hashed name on the private disk (`OrderActionController.php:70`); Laravel refuses `.php` names.
- Customer-visible models: the storefront serialises models as-is (AGENTS.md). Product descriptions are sanitised (`ProductController.php:127`); `App\Models\Price` hides `cost_amount`; the account order pages hide staff columns since D-L5-4.
- Response hardening since D-L5-5/6: Secure cookies on https, `X-Frame-Options`, `nosniff`, `Referrer-Policy`.

## How the probes run

- Fixtures: `php scripts/qa/l5-fixtures.php` makes fresh customers A and B, an unverified customer, a manager, staff with each kind of 2FA, orders with shipments, proofs, returns, notes and notifications (direct inserts, no provider call).
- Specs: `QA_BASE_URL=http://127.0.0.1:8150 npx playwright test -c e2e/readiness/playwright.config.ts l5` (30 probes); production mode: `e2e/readiness/l5/prod-mode.sh` (7 probes).
- History: `php scripts/qa/l5-secret-scan.php` (commit, path, kind; never a value).
