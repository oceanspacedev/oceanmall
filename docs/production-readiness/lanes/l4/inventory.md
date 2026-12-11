# L4 inventory: Android app and its agreement with the Web app

Scope: the Expo app in `mobile/` built for Android, driven on an emulator against this lane's backend
(`http://127.0.0.1:8140`, SQLite), and the Web storefront for the same accounts. iOS, store listing and
admin screens are out of scope.

## How the pieces connect

- App → API: every call goes through `mobile/lib/api.ts` `api()` (`lib/api.ts:275`), Bearer token from
  SecureStore key `oceanmall.token` (`lib/auth.tsx:33`), guest cart token `X-Cart-Token` from
  `oceanmall.cart-token` (`lib/api.ts:35`). Base URL from `EXPO_PUBLIC_API_URL` (`lib/config.ts:26`).
  Timeouts: 8 s default (`lib/network.tsx:92`), 45 s for provider calls (`lib/api.ts:268`).
- API routes: `routes/api.php`. Catalog is public, cart is `auth.optional`, account is `auth:sanctum`,
  and checkout writes, payment retry/sync, tracking, confirm receipt and reviews also need `verified`.
- Web: Inertia storefront (`routes/web.php`), account pages under `/account/*` (`auth`, `verified`,
  `routes/web.php:139`), profile and security under `/settings/*` (`routes/settings.php`).
- Both surfaces share the same tables: `users`, `personal_access_tokens`, `sh_carts`/`sh_cart_lines`,
  `sh_orders`, `user_addresses`, `notifications`.

## Business rules that L4 exercises (file:line)

| Rule | Where |
|---|---|
| One device per account: login deletes the account's other `mobile` tokens (owner decision) | `app/Http/Controllers/Api/V1/AuthController.php` `login()` |
| Two-step sign-in: password first, then `code` (TOTP or recovery), 5 wrong codes per 10 min per account | `AuthController.php` `login()`, `validTwoFactorCode()` |
| A password change deletes every Sanctum token (web change included); the API change keeps its own token | `app/Models/User.php:63`, `app/Http/Controllers/Api/V1/ProfileController.php:61` |
| Tokens expire after 90 days | `config/sanctum.php:57` |
| App drops a token on 401 and turns guest ("Sesi kamu sudah habis") | `mobile/lib/api.ts:307`, `mobile/lib/auth.tsx:216` |
| Launch waits for `/auth/me` at most 2.5 s, then opens as guest and retries | `mobile/lib/auth.tsx:36`, `:190` |
| Register: `email:rfc,dns` outside tests, verification mail queued, guest cart absorbed | `AuthController.php` `register()` |
| Checkout needs a verified email (route `verified`), the app shows a banner with resend/check | `routes/api.php`, `mobile/app/checkout.tsx:832` |
| Mobile cart: newest open cart with lines for the user; guest cart absorbed at login/register | `app/Support/CustomerCart.php:33`, `:142` |
| Web cart: session cart, merged into the user's cart at web login | `CustomerCart::mergeSessionCart()` `:71` |
| Max 10 per cart line | `CustomerCart::MAX_LINE_QUANTITY` |
| Place order: method must be enabled and offered, cart not empty, courier picked, COD only with a COD courier, amount within the method's range, then `CreateOrder` | `app/Http/Controllers/Api/V1/CheckoutController.php:343` |
| App place-order guard against a second tap: `busy` state check | `mobile/app/checkout.tsx:672` |
| App recovers a place-order that timed out by looking for a new unpaid order | `mobile/app/checkout.tsx:707`, `mobile/lib/checkout-helpers.ts:187` |
| Order-placed screen: hardware Back and swipe go home, not to the emptied cart | `mobile/app/order-placed.tsx:115`, `:190` |
| Unpaid order screen polls payment status about every 8 s and on app resume | `mobile/app/order/[number].tsx` |
| Offline strip only after two failed `/up` pings 1.5 s apart | `mobile/lib/network.tsx:152` |
| App is portrait only, light theme only | `mobile/app.json` `orientation`, `userInterfaceStyle` |
| Account deletion: password via `current_password:sanctum`, orders kept without customer | `AuthController.php` `destroy()`, `App\Actions\Account\DeleteCustomerAccount` |

## Providers in this environment

- `php artisan providers:status`: payment and shipping both sell through `komerce` (auto-selected).
- Payment methods enabled: COD (manual), BCA, BRI, Mandiri, BNI, Permata, BSI, CIMB Niaga, Danamon,
  Bank Neo Commerce, SMBC VA and QRIS (Komerce). Manual bank transfer is disabled.
- Couriers: 14 `rajaongkir` carriers plus the manual "Kurir Toko".
- Paid status comes from `php artisan komerce:simulate-payment ORD-...` (runs the real paid path).

## Lane setup done outside the app

- Warehouse 1 (OceanMall Cirebon) had no map pin point (hub defect D-006). Set to `-6.7063,108.5570`
  in this lane's database with tinker so Delivery quotes can run. The cpanel step itself belongs to L3.
- `mobile/.env` (gitignored): `EXPO_PUBLIC_API_URL=http://127.0.0.1:8140/api/v1`, `EXPO_PUBLIC_WEB_URL`,
  a support email. The emulator reaches the host through `adb reverse tcp:8140 tcp:8140` and
  `tcp:8081` (Metro).
- Emulator: AVD `oceanmall_l4` (Android 36, Google APIs, arm64, 2 GB RAM), written by hand under
  `~/.android/avd/` because no `avdmanager` is installed. Animations stay ON: turning
  `transition_animation_scale` to 0 makes Reanimated report reduced motion, which raises the
  dev-only LogBox toast on every cold start; that overlay is invisible to uiautomator/Maestro and
  swallows every tap near the bottom of the screen (proved with direct adb taps). The harness
  problem disappears with the animation scales back at 1.0, which is also the production truth.
- Offline simulation: airplane mode cannot cut the backend here because the app reaches it through
  adb reverse on loopback. `adb reverse --remove tcp:8140` is the faithful emulation of a lost
  network (the `/up` pings fail); restore with `adb reverse tcp:8140 tcp:8140`.
- Maestro `inputText` systematically loses the first keystroke while the keyboard opens; harness
  flows retype the field. Maestro visibility is an exact match: regexes are required for any text
  node with trailing content (flattened nested Text, full sentences).

## Tools

- Maestro 2.9.0 flows: `mobile/.maestro/*.yaml`, rerun with `~/.maestro/bin/maestro test mobile/.maestro`.
- Screenshots and command output: `docs/production-readiness/lanes/l4/evidence/`.
