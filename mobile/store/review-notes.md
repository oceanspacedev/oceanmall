# Review notes (English)

Paste the "Notes for the reviewer" block into **App Store Connect > App Review Information > Notes** and into
**Play Console > App content > App access**. Fill every `TODO` first. Then use the privacy mapping below for **App
Store Connect > App Privacy** and **Play Console > Data safety**.

## Notes for the reviewer (paste this)

```
OceanMall is the customer shopping app of OceanMall, an online store that sells physical consumer electronics and
accessories in Indonesia. Everything in the app is in Indonesian.

Payment is for physical goods that are shipped to the customer, so there is no in-app purchase. The customer pays by
bank virtual account or QRIS through our payment provider (Komerce). Card or bank details are never entered in the app.

What works without an account: browsing the catalog, search, product pages and the cart.

How to reach checkout:
1. Open any product and tap "Beli Sekarang" (or add it to the cart and open the Keranjang tab).
2. Sign in with the demo account below when asked.
   Email:    TODO(devops): production demo account email
   Password: TODO(devops): production demo account password
   The account already has a saved shipping address.
3. On the checkout screen choose a courier, choose a payment method (virtual account or QRIS) and tap "Buat pesanan".
4. The order is created and appears under Akun > Belum bayar. Payment instructions (virtual account number or QR code)
   are shown there. The order cannot be paid during review, so it stays unpaid. That is expected.

Sessions: the demo account can be signed in on several devices at the same time.

Account creation: Akun > Masuk > Daftar.

User-generated content: customers who received an order can write a product review (order detail > Tulis ulasan).
Reviews are moderated before they appear (they stay hidden until a moderator approves them). There is no chat, no
messaging and no other user-to-user interaction, and a reviewer is shown by first name and last initial next to the
review. Every review on a product page has a "Laporkan" (report) button: the reported review is hidden from the public
right away and goes back to the moderation queue.

Account deletion: Akun > Profil & keamanan > Hapus akun (asks for the password, then deletes the account).

Contact for questions: TODO(owner): <name, email, phone>
```

## Open blockers (must be solved before submitting)

All four are built (2026-10-14). What is left is owner input, not code:

- **(a) In-app account deletion.** Built: Akun > Profil & keamanan > Hapus akun (`DELETE /api/v1/auth/me`).
- **(b) Public URLs.** Pages built: `/legal/kebijakan-privasi`, `/legal/syarat-ketentuan`, `/bantuan`, `/hapus-akun`.
  They answer 404 in production until the legal text is approved (`"draft": false`, no `[TODO`) and `SUPPORT_EMAIL` or
  `SUPPORT_WHATSAPP` is set in the Laravel `.env`. Owner: approve the text and fill the contact.
- **(c) Reviewer demo account.** Built: emails listed in `REVIEWER_DEMO_EMAILS` (Laravel `.env`) are exempt from one
  device per account. Owner/Devops: create the production demo account with a saved address and list its email there.
- **(d) Per-review report.** Built: "Laporkan" button on every review, moderation in `/cpanel` > Reviews.

## Before you submit (not part of the paste block)

These are the things that make reviewers see a "broken" app if they are skipped.

- **Shipping quote quota.** Production runs on the Komerce Starter plan: Shipping Cost Check is limited to 100 requests
  per day. A pre-launch crawler plus reviewers can exhaust it and leave checkout without couriers. Devops: warm the
  quote cache for the demo address route and weight before submitting, and watch the daily quota during review week
  (`php artisan komerce:capabilities`).
- **Demo data.** The demo account needs a saved address with a Komerce destination, and the product reviewers will
  open must be in stock with a weight set.
- **Backend reachable.** The production API must be up and answer over https for the whole review window.
- **Age rating and content questions.** The app has user-generated content: purchase-verified, pre-moderated product
  reviews, visible to every visitor. Answer the Apple "User-Generated Content" capability and the Play / IARC
  user-interaction and user-generated-content questions **Yes** (describe it as pre-moderated reviews that any signed-in
  customer can report), then take the final age rating from the questionnaire result. Do
  not hard-code "4+" or "Everyone". Target audience: not for children. No ads.
- **Moderation is part of the release.** Reviews stay hidden until approved in `/cpanel` > Reviews. Someone must watch
  that list during review week and approve or delete promptly (Apple 1.2).
- **A support contact is a build requirement.** `metro.config.js` refuses to bundle a release build until
  `EXPO_PUBLIC_SUPPORT_EMAIL` or `EXPO_PUBLIC_SUPPORT_WHATSAPP` in `.env.production` holds a valid value. Put the same
  contact in the store listing.
- **The legal text must be approved.** `lib/legal-content.json` still has `"draft": true` and `[TODO ...]` markers
  (entity name, returns and warranty, retention). The release build fails until they are filled and `draft` is `false`
  (EAS profile `preview` is exempt). The same approval also unlocks the public URLs of open blocker (b).

## Privacy mapping

OceanMall collects the data below to run the store. None of it is used for tracking, none of it is sold, and none of it
is shared for advertising. The app contains no analytics, advertising or attribution SDK. Release builds report errors
and crashes to Sentry, a service provider, without account data (the last two rows). Order data goes to service
providers only to fulfil the order: the payment provider (Komerce) and the couriers (via Komerce and RajaOngkir). That is
service-provider processing, not sharing for advertising. One item is public: an approved product review is shown to
every visitor with the reviewer's first name and last initial (for example "Budi S."). All traffic to the API is https (encrypted in transit).
Payment details are entered on the payment provider's own pages only, never in the app.

| Data | Why | Linked to the user | Apple App Privacy type | Play Data safety type |
| --- | --- | --- | --- | --- |
| Name | Account, shipping label | Yes | Contact Info > Name | Personal info > Name |
| Email address | Account, order and payment emails | Yes | Contact Info > Email Address | Personal info > Email address |
| Phone number | Shipping, courier contact | Yes | Contact Info > Phone Number | Personal info > Phone number |
| Shipping address | Shipping | Yes | Contact Info > Physical Address | Personal info > Address |
| Order history | Order list, tracking | Yes | Purchases > Purchase History | Financial info > Purchase history |
| Account ID and guest cart token | Keep the session and the cart | Yes | Identifiers > User ID | Personal info > User IDs |
| Product reviews (rating, title, text; shown publicly with the reviewer's name) | Product pages | Yes | User Content > Other User Content | App activity > Other user-generated content |
| Return photos (optional, only the photos the customer attaches to a return request; seen by the customer and order staff) | Return / warranty claims | Yes | User Content > Photos or Videos | Photos and videos > Photos |
| Crash reports (stack trace, device model, OS and app version; no account, email, phone, address or device name) | Find and fix crashes | No | Diagnostics > Crash Data | App info and performance > Crash logs |
| Error reports (the same fields, for errors the app survives; an API error only as status and path) | Find and fix errors | No | Diagnostics > Other Diagnostic Data | App info and performance > Diagnostics |

Purpose for every row: **App functionality** only (not analytics, not advertising, not personalization). Apple counts
minimizing crashes as App functionality; check Play's purpose list for the two report rows, which may file diagnosing
crashes under Analytics.
Collection is required for checkout and optional for browsing. Users can delete their account in the app (Akun >
Profil & keamanan > Hapus akun) and request deletion on the web at `https://<domain>/hapus-akun`; use that URL for the
Play Data safety account-deletion question.

Notes for whoever fills the forms:

- The ten Apple types above are also declared in `ios/OceanMall/PrivacyInfo.xcprivacy` (generated from `app.json`
  `ios.privacyManifests`, and edited by hand in both because prebuild is never run in place). Keep the three places (App
  Privacy answers, privacy manifest, Play Data safety) identical.
- Confirm with the backend whether search queries or product views are logged per user. If they are, add Apple
  "Search History" and "Product Interaction" (and the Play equivalents) before submitting.
- Play "Financial features" declaration: the app does not provide financial services (it sells physical goods), so
  answer "my app doesn't provide any financial features". Check this with the owner's counsel once.
- Error and crash reports go to Sentry (project `oceanmall-mobile`, EU region) only from release builds with
  `EXPO_PUBLIC_SENTRY_DSN` (`mobile/README.md`, "Laporan error (Sentry)"). A change to what a report holds
  (`lib/error-reports.ts`) changes the two report rows, the privacy manifest and the privacy policy together. The privacy
  policy (`lib/legal-content.json`) does not mention the reports yet: add a sentence before a store build with a DSN.
  The native SDKs add a random installation id (`user.id`, on Android also `contexts.device.id`) and, on iOS, a hash of
  `identifierForVendor` (`contexts.app.device_app_hash`) to a native crash report; the project's
  Advanced Data Scrubbing rules (in place since 2026-12-26) remove them before Sentry stores the report. The two report
  rows hold only while those rules stay: without them, declare Device ID (Apple) / Device or other IDs (Play).
- Export compliance: the app only uses the operating system's https, so `ITSAppUsesNonExemptEncryption` is `false`
  and App Store Connect will not ask the export question again.
