# Mobile app and API re-audit (area: mobile)

Goal: re-check the Expo app (`mobile/`) and the API it calls (`routes/api.php`, `app/Http/Controllers/Api/V1`)
against best practice and a standard Indonesian marketplace buyer journey. Inspect only.

- Code: `/Users/apriansyahrs/Documents/Code/oceanmall-qa`, branch `qa/production-readiness`, HEAD `8a54584`. No tracked
  file changed (`git status` shows only the five untracked Wayfinder folders that were there before).
- Known items read first and not repeated: `docs/production-readiness/REPORT.md`, `defects.tsv`, `lane-defects.tsv`,
  and the L4 lane (`lanes/l4/inventory.md`, 28 scenarios).

## Commands run

| Command | Result |
|---|---|
| `cd mobile && npm test` | 31/31 pass, 9 suites |
| `cd mobile && npx tsc --noEmit` | exit 0 |
| `php artisan route:list --path=orders --json` (throttle middleware per route) | see A-mobile-01 |
| Throwaway PHPUnit probe in the session scratchpad (`probe/MobileAuditProbeTest.php`, run by path, not in the repo) | see A-mobile-02, A-mobile-03 |

## Summary

| id | sev | category | one line | label |
|---|---|---|---|---|
| A-mobile-01 | medium | bug (parity) | API cancel / returns / payment-proof / confirm-received have no rate limit; web has 10/min | verified |
| A-mobile-02 | medium | best-practice (account access) | Email change needs no password and tells the old address nothing (API and web) | verified |
| A-mobile-03 | low | bug | `verified` 403 reaches the app in English and blocks order actions after an email change | verified |
| A-mobile-04 | low | bug | GET /checkout and cancel wait on a provider but use the 8 s app timeout | verified (code), timing inferred |
| A-mobile-05 | low | bug | Cart summary lists inclusive PPN as an extra "Pajak" row | verified (code) |
| A-mobile-06 | low | docs | Store review notes and listing still say account deletion, public URLs and review report are "not built" | verified |
| A-mobile-07 | medium | missing-feature | QRIS cannot be paid on the same phone: no "Simpan QRIS" / share | verified |
| A-mobile-08 | medium | missing-feature (parity) | App cannot attach return photos or a transfer proof; API and web can | verified |
| A-mobile-09 | medium | missing-feature | Customer is never told about return decisions, refunds, rejected proofs, or a VA about to expire | verified |
| A-mobile-10 | medium | needs-owner-decision | No push notifications at all | verified |
| A-mobile-11 | low | missing-feature | No universal links / Android App Links | verified |
| A-mobile-12 | low | missing-feature | No minimum-version / force-update path | verified |
| A-mobile-13 | low | needs-owner-decision | Fixed 90-day token signs active shoppers out | verified |
| A-mobile-14 | medium | needs-owner-decision | A paid order cannot be cancelled by the buyer before it ships | verified |
| A-mobile-15 | low | needs-owner-decision | Pin point is a typed "lat,lng" field, no map | verified |
| A-mobile-16 | low | needs-owner-decision | Registration consent is not recorded; web register shows no legal links | verified |
| A-mobile-17 | low | best-practice | Redirect drivers open the payment page with `openBrowserAsync`, not an auth session | inferred |

## Clear defects, safe to fix in code

### A-mobile-01 (medium, bug, parity) — API order actions are unthrottled

Evidence (verified, `php artisan route:list --path=orders --json`):

```
account/orders/{order}/cancel          ThrottleRequests:10,1
account/orders/{order}/payment-proof   ThrottleRequests:10,1
account/orders/{order}/returns         ThrottleRequests:10,1
account/orders/{order}/confirm-received  (none)
api/v1/orders/{number}/cancel          (none)
api/v1/orders/{number}/confirm-received (none)
api/v1/orders/{number}/payment-proof   (none)
api/v1/orders/{number}/returns         (none)
```

`routes/api.php:72-75`; `bootstrap/app.php` registers no global API throttle. `UploadPaymentProof::canUpload()`
(`app/Actions/Account/UploadPaymentProof.php:20-31`) only checks the order state, so there is no per-order cap: every
call stores the file (`:51`, up to 5 MB by `OrderController.php:439`) and writes an audit `OrderNote`.

Failure: a verified customer with a pending manual-transfer order loops `POST /api/v1/orders/ORD-x/payment-proof` with a
5 MB file. Each call adds 5 MB to `storage/app/payment-proofs/{id}` and one proof row to Finance's queue, with no limit.
Exposure exists once the owner enables manual bank transfer (disabled in the L4 environment).

Fix: put the web limit on the four API routes (`->middleware('throttle:10,1')`, or a named limiter keyed by user like
the other `mobile-*` limiters in `AppServiceProvider::configureRateLimits()`). Optionally refuse a new proof while one
is still pending.

### A-mobile-02 (medium, best-practice, account access) — email change without re-authentication

Evidence (verified by probe): `PATCH /api/v1/auth/profile` with only `first_name`, `last_name`, `email` returned 200 and
changed the account email. `app/Http/Controllers/Api/V1/ProfileController.php:16-46` validates no password; the web
`settings/profile` update (`routes/settings.php:13`, `app/Http/Controllers/Settings/ProfileController.php:42`) is the
same. No mail goes to the old address (no such notification in `app/Notifications`). The app offers "Ubah email"
(`mobile/app/profile-edit.tsx:32`).

Failure: anyone holding the unlocked phone (tokens live 90 days) changes the email to theirs, runs "Lupa kata sandi"
for the new address, sets a password. The password change deletes every token, so the real owner is signed out and
cannot recover the account by email. Tokopedia and Shopee ask for a password or OTP before an email change.

Fix: require `current_password:sanctum` (API) and `current_password` (web) when `email` is dirty, and queue a short
"email akunmu diubah" notice to the old address. This is account-access code, so per AGENTS.md it needs a
cross-family review of the diff.

### A-mobile-03 (low, bug) — unverified-email 403 is English and blocks existing-order actions

Evidence (verified by probe, locale `id`): an unverified user calling `POST /api/v1/orders/ORD-NOPE/cancel` got
`403 {"message": "Your email address is not verified."}`. Laravel's `EnsureEmailIsVerified` calls
`abort(403, 'Your email address is not verified.')` without `__()`
(`vendor/laravel/framework/src/Illuminate/Auth/Middleware/EnsureEmailIsVerified.php:36`), so `lang/id.json:99` is
never used. The test that guards it only asserts the translation string
(`tests/Feature/QaRegression/StandaloneAuditFixesTest.php:100-104`), not the response. The app shows the raw message:
`FRAMEWORK_COPY` in `mobile/lib/api.ts:107-108` does not match it, and `errorMessage()` returns it at `:190`.

Failure: a customer changes email in the app (A-mobile-02 sets `email_verified_at` to null), opens an order on its way
and taps "Lacak", "Pesanan diterima", "Ajukan retur", "Batalkan" or "Bayar ulang". All of them are behind `verified`
(`routes/api.php:61-82`) and each shows an English sentence until the new address is verified.

Fix: translate the 403 in `bootstrap/app.php` exception rendering (or a small subclass of the middleware), and in the
app map that 403 to the existing verify banner with "Kirim ulang". Consider moving track and confirm-received out of
`verified`, since they act on orders that already exist.

### A-mobile-04 (low, bug) — two provider-bound calls use the 8 s default timeout

Evidence (verified by code): `mobile/lib/api.ts:262-268` says provider calls need `PROVIDER_TIMEOUT_MS` (45 s). Two
calls that wait on a provider do not pass it:
- `GET /checkout` at `mobile/app/checkout.tsx:242`. The server quotes couriers on that request
  (`CheckoutController::show` → `quoteCart`), live on a cold cache.
- Cancel at `mobile/app/order/[number].tsx:451`. `CancelCustomerOrder::handle()` cancels
  `throughPaymentProvider: true` (`app/Actions/Account/CancelCustomerOrder.php:58-64`); Komerce calls use
  `KOMERCE_TIMEOUT` 30 s (`app/Integrations/Komerce/config/komerce.php:106`).

Failure (timing inferred): Komerce answers in 10 s. The app aborts at 8 s and says "Koneksi lambat. Coba lagi, ya."
while the server finishes the cancel. The screen still shows the VA and "Bayar" until the next poll, and a retry says
the order cannot be cancelled. On checkout a cold quote shows the error screen instead of couriers.

Fix: pass `timeoutMs: PROVIDER_TIMEOUT_MS` on both, and on `TimeoutError` reload the order as `retryPayment` already
does (`order/[number].tsx:394-399`).

### A-mobile-05 (low, bug) — cart shows inclusive PPN as an added row

Evidence (verified by code): `mobile/components/cart-body.tsx:431` renders "Pajak" whenever `tax > 0`. Checkout hides
inclusive tax (`mobile/app/checkout.tsx:1506`, `!taxInclusive && tax > 0`) and order detail says "PPN (termasuk)"
(`mobile/app/order/[number].tsx:1010`). The API sends `tax_inclusive` (`app/Support/CustomerCatalogPresenter.php:105`).

Failure: with an inclusive PPN zone the cart reads "Total harga Rp111.000 / Pajak Rp11.000 / Total Rp111.000", which
looks like a wrong sum. Latent today: production PPN is exclusive (D-FV-001).

Fix: use the checkout condition, or label the row "PPN (termasuk)".

### A-mobile-06 (low, docs) — store submission docs contradict the code

Evidence (verified): `mobile/store/review-notes.md:44-46` says "None of the four exists today... no account-deletion
endpoint, no review-report endpoint and no public web pages", and the reviewer paste block (`:37-38`) still has the
TODO about where deletion and report live. `mobile/store/listing-id.md:25` says the Play deletion URL "Belum ada ... penghapusan akun dari dalam aplikasi juga belum ada", and `:100-110` lists (a) and (b) as not built.
The code has all of them: `DELETE /api/v1/auth/me` (`routes/api.php:50`) with `components/delete-account-sheet.tsx`,
`POST /api/v1/catalog/reviews/{review}/report` (`routes/api.php:79`), `/legal/*` and `/hapus-akun`;
`store/README.md:14` already strikes (b) through.

Failure: the owner fills Play Data safety from these files and declares no deletion path or leaves the URL empty, or
pastes a reviewer note that does not say where deletion is. Either can bounce the review under Apple 5.1.1(v) and the
Play account-deletion policy.

Fix: rewrite the "Open blockers" sections and the paste block to point at Akun → Profil & keamanan → Hapus akun, the
review "Laporkan" button and `https://<host>/hapus-akun`. The owner's checkout already has uncommitted edits to
`mobile/store/listing-id.md` and `review-notes.md` (session-start git status), so check those first.

### A-mobile-07 (medium, missing-feature) — QRIS cannot be paid on the same phone

Evidence (verified by code): `mobile/components/payment-panel.tsx:157-164` shows only the QR (190 px) and "Scan QRIS
dari aplikasi m-banking atau e-wallet kamu."; the guide (`mobile/lib/payment-guides.ts:224-233`) says "arahkan ke kode
QR". No save or share action exists, and no `expo-media-library` or `expo-sharing` is installed. QRIS is the only
e-wallet route on Komerce (`KomercePaymentMethodSeeder.php:70`: "GoPay, OVO, Dana, ShopeePay, m-banking").

Failure: a shopper on one phone picks QRIS, gets a QR on the same screen the e-wallet camera would need, and abandons
or hunts for the screenshot trick. Tokopedia, Shopee and Blibli offer "Download/Simpan QRIS" so the shopper can pick the
image from the gallery inside GoPay, DANA, OVO or m-banking.

Fix: a "Simpan QRIS" button (QR ref `toDataURL` → PNG, then the share sheet with `expo-sharing`, which needs no
permission, or `expo-media-library` add-only with `NSPhotoLibraryAddUsageDescription`), and a guide step "Simpan QR,
lalu pilih unggah dari galeri di aplikasi e-wallet". A new native module needs a new build.

### A-mobile-08 (medium, missing-feature, parity) — no return photos and no transfer proof from the app

Evidence (verified by code):
- Returns: the API accepts `evidence[]`, up to 5 files of 5 MB (`app/Http/Controllers/Api/V1/OrderController.php:412-413`),
  and the web form sends them (`resources/js/pages/account/order-show.vue:508`). The app posts JSON with no evidence
  (`mobile/app/order/[number].tsx:653-661`).
- Transfer proof: on Android and iOS the button reads "Unggah lewat Web" (`:1107`) and opens
  `${WEB_URL}/account/orders/{id}` in the system browser (`:580-584`). That page needs a web session; the app signs in
  with a Bearer token only, so the shopper must sign in again on the website (and pass 2FA when on).

Failure: a buyer gets a broken item and files "Barang rusak / cacat" in the app with no photo. Staff must chase
evidence by WhatsApp, where marketplaces require photos or an unboxing video at filing time. A manual-transfer buyer
leaves the app, meets a login form and may not come back (relevant once manual transfer is enabled).

Fix: add `expo-image-picker` (library only, no camera permission needed with the system picker) or
`expo-document-picker`, and send multipart `evidence[]` / `proof` to the existing endpoints. Then A-mobile-01's throttle
matters.

### A-mobile-09 (medium, missing-feature) — no notice for return decisions, refunds, rejected proofs, or VA deadline

Evidence (verified): `app/Enums/OrderNotificationType.php:9-14` has only awaiting_payment, order_placed, paid, shipped,
delivered and cancelled. `app/Actions/Cpanel/ProcessReturnRequest.php`, `app/Actions/Orders/RecordOrderRefund.php` and
`app/Actions/Cpanel/VerifyPaymentProof.php` dispatch no notification or event (grep for
`notify|Notification|event(|dispatch` returns nothing), and no listener covers them (`AppServiceProvider.php:226-249`).
No reminder before `expiry_date` exists (grep `reminder|pengingat` in `app` is empty).

Failure: Finance rejects a transfer proof; the customer is told nothing and the order expires unpaid. A return is
approved and refunded; the customer only sees it if they open that order. A VA expires with no "1 jam lagi" nudge, the
standard conversion lever in Indonesian checkouts.

Fix: add types (`return_approved`, `return_rejected`, `refunded`, `proof_rejected`, `payment_reminder`) to
`NotifyOrderCustomer`, call it from those three actions after commit, and a scheduled reminder at about 60 minutes before
expiry for unpaid orders of online drivers. These feed the app's Notifikasi screen and mail now, and push later.

### A-mobile-11 (low, missing-feature) — no universal links / App Links

Evidence (verified): `mobile/app.json` has no `ios.associatedDomains` and no Android `intentFilters`;
`android/app/src/main/AndroidManifest.xml` filters only the `oceanmall` scheme. The code marks it as pending
(`mobile/app/product/[slug].tsx:353`, `mobile/app/+native-intent.tsx:2`). The payment return page deep-links to
`oceanmall://order/{n}` (`routes/web.php:116-129`).

Failure: a shared product link or an order email opens the web storefront, not the installed app. Any Android app can
also register `oceanmall://`. The return link carries only the order number, so the data risk is low.

Fix: serve `/.well-known/assetlinks.json` and `apple-app-site-association` from Laravel, add `autoVerify` intent
filters and `associatedDomains`. `+native-intent.tsx` already maps https paths.

### A-mobile-12 (low, missing-feature) — no minimum supported version

Evidence (verified): no version header or config endpoint (grep `min_version|force.?update|X-App-Version` in `app`,
`routes`, `mobile/lib|app|components` is empty); OTA is off (`AndroidManifest.xml` `expo.modules.updates.ENABLED=false`).
The only precedent is a hand-written message for old builds without a 2FA field (`AuthController.php:110-116`).

Failure: an API or payment change that old builds cannot handle leaves those users on a broken checkout with no prompt
to update.

Fix: send `X-App-Version` from `api()`, add `GET /api/v1/app/config` with `min_supported_version` and store URLs, and
show a blocking "Perbarui aplikasi" screen below it.

### A-mobile-17 (low, best-practice, inferred) — redirect payment page in a browser sheet

Evidence: `mobile/lib/browser.ts:39-49` uses `WebBrowser.openBrowserAsync`; the return page answers with a meta refresh
to `oceanmall://order/{n}` (`routes/web.php:116-129`). Komerce VA and QRIS render in-app, so this only runs for redirect
drivers (`MidtransDriver.php:213`, `XenditDriver.php:145`).

Failure (inferred, not run): after a Midtrans or Xendit payment, iOS asks "Buka di OceanMall?" and the Safari sheet stays
over the app; on Android Chrome can block a script-less custom-scheme redirect without a user gesture, leaving the
shopper on "Mengalihkan kembali...".

Fix: when switching to a redirect provider, use `openAuthSessionAsync(url, 'oceanmall://order/')`, which closes the
sheet on the redirect.

## Needs a business decision by the owner

### A-mobile-10 (medium) — no push notifications

Evidence (verified): no `expo-notifications`, no device-token route or table (`routes/api.php`, grep `push|fcm|device_token`
in migrations), no `POST_NOTIFICATIONS` permission. `mobile/lib/notifications.tsx:14-41` refreshes the unread count
only when a screen gains focus.

Failure: payment confirmed, parcel shipped or delivered, VA about to expire: the phone says nothing unless the app is
open on that screen. Every Indonesian marketplace app pushes these.

Decision needed: FCM/APNs accounts, which events push, an Android 13+ permission prompt, and the matching update of
the iOS privacy manifest, App Privacy and Data safety answers. Build after A-mobile-09 so the events exist.

### A-mobile-13 (low) — fixed 90-day sign-out

Evidence (verified): `config/sanctum.php:57` 90 days; Sanctum compares against `created_at`
(`vendor/laravel/sanctum/src/Guard.php:128`), so use does not extend it.

Failure: a daily shopper is signed out on day 90, possibly at checkout. Marketplace apps keep active users signed in.

Option: on `/auth/me`, swap a token older than about 30 days for a new one, keeping 90 days as the idle limit.

### A-mobile-14 (medium) — buyer cannot cancel a paid order before it ships

Evidence (verified): `CancelCustomerOrder::canCancel()` requires `payment_status` Pending
(`app/Actions/Account/CancelCustomerOrder.php:27-29`); app and web share it.

Failure: a buyer pays, then wants out before packing. Shopee and Tokopedia offer "Ajukan pembatalan" with automatic
refund; here the only path is WhatsApp or email.

Options: a cancellation request that staff approve, with `RecordOrderRefund` and stock release (ties to D-L1-007), or
keep support-only and say so on the order page.

### A-mobile-15 (low) — pin point typed by hand

Evidence (verified): when a driver `RequiresCoordinates`, the app shows a text field "Koordinat lokasi (opsional)" with
placeholder `-6.200000,106.816666` (`mobile/app/checkout.tsx:1079-1090`, `mobile/app/addresses.tsx:551`); no map or
location module is installed. The server falls back to Nominatim geocoding or the warehouse pin
(`app/Shipping/DestinationCoordinateResolver.php:13-27`).

Failure: on Komerce Delivery (not on the Starter plan), instant and same-day prices use a city-level point.

Decision: build a map pin ("Tandai lokasi") when the plan is upgraded; it adds a location permission and a privacy entry.

### A-mobile-16 (low) — registration consent not recorded

Evidence (verified): the app uses "Dengan mendaftar, kamu menyetujui Syarat & Ketentuan dan Kebijakan Privasi"
(`mobile/app/register.tsx:355`); `AuthController::register()` stores no acceptance time or policy version. The web
register page shows no legal links at all (`resources/js/pages/auth/register.vue` has no "Syarat" or "Kebijakan").

Failure: under UU PDP (UU 27/2022) the store must be able to show when and to which policy version a customer agreed.

Option: store `terms_accepted_at` and a policy version on both surfaces, and add the same sentence to web register.

Also absent, owner priority only: wishlist (no table or route on web or app).

## Checked and fine

- Token storage: SecureStore on native (`mobile/lib/storage.ts`), Keychain leftovers dropped on a fresh install
  (`mobile/lib/auth.tsx:83-102`), Android `allowBackup=false` with SecureStore backup rules. The Expo web target uses
  localStorage, but that build is not shipped.
- 401: token dropped, guest UI, Indonesian "Sesi kamu sudah habis" (`mobile/lib/api.ts:307-310`, `auth.tsx:215-224`);
  revoked or suspended tokens fail in Sanctum (`AppServiceProvider.php:294-295`).
- 2FA login: code asked after the password, 5 tries per 10 minutes per account, recovery codes consumed
  (`AuthController.php:106-144`), app field at `mobile/app/login.tsx:42-60`.
- Place order: client busy guard, server lock `checkout.create-order.{cart}` (`app/Actions/CreateOrder.php:72-74`),
  timeout recovery by order lookup (`checkout.tsx:730-748`); amount range, COD and confirm-first rules match web; the
  split-shipment summary rate carries the summed price (`Api/V1/CheckoutController.php:280-288`).
- Account deletion in-app, refused with active orders or for staff (`app/Actions/Account/DeleteCustomerAccount.php`).
- Email verification link works with no web session (`VerifyEmailLinkController`).
- Legal pages in-app, `draft: false` (`mobile/lib/legal-content.json`); review report endpoint for Apple 1.2.
- Permissions: INTERNET and VIBRATE only; storage and overlay removed; nothing requested that is not used. The iOS
  privacy manifest lists only data the app sends.
- Catalog endpoints scope products to `publish`, related products too (`CatalogController.php:177-229`).
- `npm test` 31/31 and `tsc` clean at HEAD.

## Known items, not re-reported

D-L4-001 (store build inputs), D-L4-002 (exact-phrase search), D-L5A-006/007 (Expo advisories), one-device login and
the demo-account exemption (owner decision, `REVIEWER_DEMO_EMAILS`), D-L1-005 (VA payable after cancel), D-L7-010
(no error monitoring; the mobile app has no crash reporter either, listed as open in `mobile/store/README.md:121-123`).
