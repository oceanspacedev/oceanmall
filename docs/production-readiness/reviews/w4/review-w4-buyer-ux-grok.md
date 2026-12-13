# Review: qa/w4-buyer-ux (8a54584..500b921)

Reviewer: grok-4.7 (independent of the implementer). Inspect only. No tracked file in the worktree was changed.

Range: `8a54584..500b921` on `/Users/apriansyahrs/Documents/Code/oceanmall-qa-lanes/w4-buyer-ux`, HEAD `500b921`. Nine commits, one per finding. Commands ran in that directory.

## Verdict

ACCEPT-WITH-FIXES

The order-total move, the delayed payment mail, QRIS name parsing, return-photo limits, and old JSON clients hold. Two buyer-facing holes do not: a tab that comes back after the deadline never re-checks a payment that may already have succeeded, and the new sitemap lists a product whose page is a 404. The photo-library *add* purpose string is declared and never used.

## Tests

| Command | Result |
|---|---|
| `php -d memory_limit=1G vendor/bin/phpunit` on `OrderStatusMailTest`, `StorefrontSeoTest`, `CatalogOrderTest`, `ReturnEvidenceApiTest`, `IndonesianCustomerCopyTest`, `StorefrontLegalLinksTest`, plus the probe below | 22 passed, 169 assertions |
| `cd mobile && npm test` | 37 passed, 12 suites |
| Node replay of `parsePaymentDeadline` / `nextPollDelay` (V8) and JavaScriptCore `Date.parse` of Komerce expiry strings | see payment section |
| Probe (outside the repo) | `/private/tmp/claude-501/-Users-apriansyahrs-Documents-Code-oceanmall/98ecba4e-ea19-4a82-b88c-7784fab7f017/scratchpad/audit2/review-probe/BuyerUxReviewProbeTest.php` |

The probe reimplemented the pre-change formula and compared it to `OrderTotals::of` for the cases below. It also unserialized the queued mail after a status change, checked the mail body against a second customer, fetched JSON-LD, and posted a JSON return.

## 1. Checkout totals — same numbers as before

`OrderTotals` (`app/Support/OrderTotals.php`) is the account-page and API formula moved, not rewritten. Web `Account\OrderController::show` and `Api\V1\OrderController::show` pass the same shipment collection they used to sum inline. The mail loads every shipment of that order (`where order_id`) plus `shippingOption`, which is the same set.

Probe, legacy formula versus `OrderTotals`, all equal:

| Case | What was set | Result both sides |
|---|---|---|
| Exclusive PPN, coupon, two parcels | lines 50.000 + 50.000, discount 10.000, tax 9.000, parcels 6.000 + 4.000, `price_amount` 109.000 | subtotal 100.000, discount 10.000, shipping 10.000, tax 9.000, `tax_inclusive` false, total 109.000 |
| Inclusive PPN | line 111.000, tax 11.000, parcel 15.000, `price_amount` 126.000 | shipping 15.000, `tax_inclusive` true, total 126.000 |
| COD | line 100.000, parcel 15.000, tax 0, `price_amount` 115.000 | total 115.000. Nothing is added for COD. Same as the old summary, which also ignored the COD flag |
| Refund | exclusive shape totaling 126.000, plus a `Refunded` row of 40.000 | `OrderTotals.total` stays 126.000. API `breakdown.total` 126.000, `breakdown.refunded` 40.000, `totals.adjustment` 1.000 (tax minus discount). Refund was never inside the old total |
| Multi-parcel | live parcel 7.000, cancelled parcel 9.000 | shipping 7.000 (cancelled dropped) |
| Reship | cancelled parcel cost 12.000 superseded by a 0-cost replacement | shipping 12.000 (inherited once, not doubled) |
| Order from before parcels | no shipment rows, carrier option price 18.000, `price_amount` 118.000 | shipping 18.000 |
| All parcels cancelled | one cancelled parcel cost 12.000 | shipping 12.000, via the old fallback that still sums non-superseded costs when nothing is live |

No schema change. An order written before this commit is read from the same columns (`unit_price_amount`, `discount_amount`, `tax_amount`, `price_amount`, shipment `cost` / reship metadata, `shippingOption.price`).

The new mail's table total is `OrderTotals.total` (`price_amount`). It does not repeat the "Sudah direfund" / "Direfund" line the account page and the app show beside that total. The total figure itself matches. "Total bayar" in the payment block uses the provider instruction amount when that field is numeric, so a QRISLY unique-code amount can sit next to the order total. That split is the existing A-QRIS-09 amount, not a change to the order total.

## 2. Payment display — one hole

QR / VA hide is gated on the countdown, and the countdown uses the same WIB parse as the app.

- Still payable: `parsePaymentDeadline` of `2026-08-04 23:00:00` and of `2026-08-04T23:00:00` is `2026-08-04T16:00:00.000Z` (23:00 WIB). Komerce's microsecond form `2026-08-05T05:04:54.252204638+07:00` parses in V8 and in JavaScriptCore on this machine. Empty and `not-a-date` return null, and a null deadline does not set `expired`, so the QR/VA stays up.
- Expired: `payment-instructions-panel.vue` renders the VA/QR only in the `v-else-if` under `v-if="expired"`. At `remaining <= 0` the QR and the VA are replaced by the expired alert. Mobile `PaymentPanel` returns the expired strip and does not render the number or the QR. `order-placed.tsx` sets `showPayment` only when `!expired`.
- Polling while the tab stays visible stops at the deadline. `nextPollDelay` at the deadline returns null. One millisecond before, it returns 1501 ms, so the visible tab gets one check just after the deadline, then stops. `npm test` covers the app's exact-boundary rule (`expires === now` needs renewal) and the WIB zoneless parse.

Merchant name: `mobile/lib/qris.ts` and `resources/js/lib/qris.ts` are the same top-level TLV walk. `mobile/__tests__/qris.test.ts` passed: tag 59 inside template 26 (`5900000000000001`) is not the name; the top-level name `OCEANMALL STORE` is, trailing space trimmed. `null`, `''`, a truncated value (`5920SHORT`), and a whitespace-only tag 59 return null. A non-digit length returns null. No throw.

Failure that should be fixed.

Input: checkout success (or the order page) is open, QRIS/VA deadline 15:00, buyer switches to a wallet (`document.hidden` clears the timer), pays at 14:59, webhook marks the order paid, buyer returns at 15:00:05.

`usePaymentStatusPolling` `onVisibility` runs a check only when `end === null || Date.now() < end`. After the deadline that is false. `schedule` then calls `nextPollDelay`, which returns null. No `sync-payment` request. The page still has the unpaid props: badge "Kedaluwarsa", QR hidden, and on the order page `paymentNeedsRenewal` is true, so "Buat ulang pembayaran" is shown from the stale `canRetryPayment`. A fresh load of the order is fine (paid, no retry). The page they actually return to is not. If the webhook has not landed yet, that retry creates a second VA/QR for a payment already made.

The comment on `usePaymentStatusPolling` says coming back checks once, because the buyer paid in another app. The condition excludes the moment they come back at or after the deadline, which is when that payment is easiest to miss.

Related, not a separate reject: a redirect action (Midtrans / Xendit) never consults the countdown, so a stale page keeps "Lanjutkan pembayaran" after the client deadline. A fresh `paymentAction()` is already null once the server considers the attempt over. Same stale-page gap.

Also fix, smaller: a VA whose `expiry_date` is null is a real Komerce payload (`KomercePaymentInstructionsTest`, `KOMPAY-SUCCESS-1`). `nextPollDelay(deadline=null)` returns 60s forever, so an open tab calls the provider once a minute with no cap. The old success page stopped after 12 polls. With a deadline, polling does stop.

A device clock set ahead of the server hides a still-payable QR/VA by the same amount. The instant itself is absolute (WIB offset applied), so a correct clock in any zone is fine. The app compares with `serverNow()`; the new web countdown uses `Date.now()` with no offset.

## 3. Order e-mail — holds

`OrderStatusMail` implements `ShouldQueue`. `withDelay` adds one minute only for `AwaitingPayment`. `OrderStatusMailTest` (queue fake) asserts that delay is at least 55s. Other types stay on the queue with no extra delay.

`shouldSend` is `awaitingPayment()` for that type only: status not cancelled, and payment status pending, authorized, or null. Probe: serialize the notification, mark the order paid, unserialize (the queue reloads the order), `shouldSend` is false. Same after status cancelled. Still true if it is set back to pending. `OrderStatusMailTest` also asserts a paid order produces no message.

The rendered shipped mail for customer Sari contains `Jl. Hanya Sari No. 1` and does not contain the other customer's street `Jl. Rahasia Budi No. 99`, the name Budi, or order `ORD-BUDI`. `NotifyOrderCustomer` notifies `$order->customer` only. Address lines go through `e()`. The order link is that order's account URL, which 403s for anyone else.

## 4. SEO / sitemap — published catalog is right, same-day schedule is not

`StorefrontSeoTest` passed: JSON-LD price 149000 IDR, out-of-stock availability, category meta, sitemap includes a published product and an enabled category, and excludes `published_at` next week, `is_visible` false, and `is_enabled` false.

Probe on a published product with `cost_amount` 7.770.019: the `ld+json` block does not contain `7770019` or `cost_amount`. Keys were `@context`, `@type`, `name`, `description`, `sku`, `offers`. No attribute bag. `Price` hides `cost_amount`; the builder never reads it. `toBase()` on the sitemap query applies global scopes, so soft-deleted rows stay out.

`public/robots.txt` is:

```
User-agent: *
Disallow: /cart
Disallow: /checkout
Disallow: /account
```

Those prefixes cover `/checkout/success` and `/account/orders`.

Failure that should be fixed.

Input: `is_visible` true, `published_at` = now + 4 hours (same calendar day). `GET /shop/nanti-hari-ini` is 404, because `Product::isPublished()` compares the timestamp. `GET /sitemap.xml` contains `/shop/nanti-hari-ini`. Probe stderr: `PROBE later-today in sitemap: yes`.

`SitemapController` uses `scopes('publish')`, and `scopePublish` is `whereDate('published_at', '<=', now())`. The date matches today, so a product that is not on sale yet is handed to crawlers as a 404. Drafts a week out and hidden products are excluded. The date-only scope is older than this branch and already drives the catalog; the sitemap is what newly publishes the 404.

## 5. Mobile permissions and return photos

Used and justified:

- Camera: `addReturnPhotos('camera')` calls `requestCameraPermissionsAsync` and `launchCameraAsync`. `NSCameraUsageDescription` is in `Info.plist` and `app.json` (`expo-image-picker` `cameraPermission`). Android `CAMERA` is merged from `expo-image-picker@56.0.25`'s manifest (`uses-permission android.permission.CAMERA`). The app manifest removes `RECORD_AUDIO`; the plugin sets `microphonePermission: false`.
- Photo library read: `launchImageLibraryAsync` for return photos. `NSPhotoLibraryUsageDescription` matches that. Gallery selection does not call a separate permission prompt; the purpose string is the one the picker plugin installs.

Not used:

- `NSPhotoLibraryAddUsageDescription` ("OceanMall menyimpan gambar QRIS ke Foto saat kamu memilih Simpan Gambar") is in `Info.plist` and `app.json`. `saveQr` in `payment-panel.tsx` writes a cache file and calls `expo-sharing` `shareAsync`. The comment in that function says the app does not ask for photo access. Nothing calls a photo-library add API. Drop the purpose string, or App Review is looking at a permission the binary does not use.

Limits: client `RETURN_EVIDENCE_MAX_FILES` 5 and `RETURN_EVIDENCE_MAX_BYTES` 5 MiB, jpg/png/webp only. HEIC is skipped. `npm test` covers that. API rules are unchanged: `evidence` nullable, max 5, each `mimes:jpg,jpeg,png,webp,pdf`, `max:5120` (kilobytes). Probe: JSON `POST /api/v1/orders/{number}/returns` with `items[].order_item_id` as an integer and no file returns 201. Six images return 422. A 5121 KB file returns 422. Old JSON clients are on the same rules as before this range; the API diff only swapped the totals block.

A picked asset with `fileSize` null is treated as 0 bytes on the client, so the 5 MB check does not run. The API still rejects the oversized body. Not a bypass.

## 6. Catalog sort, legal links, Indonesian copy

Catalog: `applyCatalogSort` now ends every branch on the product id (`latest` uses `id` desc). `CatalogOrderTest` passed: 25 products with one `created_at`, web and API page 1+2 equal the id-desc list, no repeats. Search orders name matches first, then name, then id (`Botol Ocean`, `Ocean Tee`, then the SKU-only charger). Collection sort still accepts only `name` or `latest`; a price sort there was already treated as latest. Response fields are unchanged.

Legal: footer and register link Syarat, Privasi, and (footer) pengembalian and bantuan only when `LegalContent::links()` is non-null, i.e. the pages are not 404. The returns href is the terms URL plus the slug of the heading that contains "pengembalian". That heading is "6. Pembatalan, pengembalian, dan garansi", and `legal/show.blade.php` uses the same `Str::slug` as the `h2` id. `StorefrontLegalLinksTest` passed.

Copy: unverified API cancel returns "Verifikasi alamat emailmu terlebih dahulu sebelum melanjutkan." Place-order of an unpublished product is Indonesian. Proof and return statuses on the order page map to Indonesian labels; an unknown status still falls through to the raw code. The new expired badge says "Kedaluwarsa".

## Fixes

1. In `usePaymentStatusPolling`, when the tab becomes visible at or after the deadline, run one status check before treating the payment as expired. Do not offer "Buat ulang pembayaran" off stale props until that check returns.
2. Keep `/sitemap.xml` to products `isPublished()` would actually render (`published_at <= now()` and visible). A same-day future `published_at` must not be listed.
3. Remove `NSPhotoLibraryAddUsageDescription` (Info.plist and app.json). Simpan QRIS does not write to the photo library.
4. Cap status polling when the provider sent no deadline, so a null `expiry_date` does not call sync forever.

ACCEPT-WITH-FIXES
