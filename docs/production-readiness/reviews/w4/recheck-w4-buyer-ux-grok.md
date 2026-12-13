# Recheck: 791c6e6 on qa/w4-buyer-ux

Reviewer: grok-4.7 (independent of the implementer). Inspect only. No tracked file in the worktree was changed. The main checkout at `/Users/apriansyahrs/Documents/Code/oceanmall` was not used.

Commit: `791c6e688c6ab1c75d52ff0af6a30e5ec4ae571c` (HEAD of `/Users/apriansyahrs/Documents/Code/oceanmall-qa-lanes/w4-buyer-ux`). Prior review: `review-w4-buyer-ux-grok.md`, ACCEPT-WITH-FIXES.

Asked: does this commit close (1) a tab that returns after the deadline re-checks payment once and cannot spam `sync-payment`, and a VA with no expiry stops polling after a bound; (2) the sitemap omits a product scheduled for later today. Also judge the unchanged `NSPhotoLibraryAddUsageDescription` reason.

## Tests

| Command | Result |
|---|---|
| `php -d memory_limit=1G vendor/bin/phpunit --filter StorefrontSeoTest` in the worktree | 4 passed, 32 assertions, 1.06s |

A node model of `nextPollDelay` plus the composable's timer / hide / show rules (same constants as `resources/js/lib/payment-deadline.ts` and `resources/js/composables/usePaymentDeadline.ts`) produced the timings below. It was not written into the repo.

## 1. Payment — the return check is not once, and one return path still does nothing

`usePaymentStatusPolling` dropped the deadline test from `onVisibility`. A visible return calls `run()` when `active()` and `Date.now() - lastCheck > 10_000`, then `schedule()`. `nextPollDelay` returns null once `deadlineMs - nowMs <= 0`, so the interval does not resume after the deadline. The route `account.orders.sync-payment` is `throttle:12,1`.

That is not "one check, then stop".

`run()` on show does not set a latch, and it does not increment `attempt`. Every later show that is more than 10s after `lastCheck` posts again, for as long as `paymentAction` is still `instructions`, `qr`, or `redirect` (`canCheckStatus` on `checkout-success.vue` and `order-show.vue`). Model: 31 shows, 11s apart, starting 5s after the deadline, with the interval already stopped: 31 `sync-payment` posts, and `nextPollDelay` stayed null. Spacing of 11s is about 5.5 posts a minute, under the route's 12 per minute, so the throttle does not cut it off. An open tab that nobody hides does stop.

The 10s guard also drops the return the grace timer was for. While the tab stays visible, the last poll before the deadline arms one more check at `remaining + 1500` ms, which lands 1.5s after the deadline. Hiding clears that timer (`onVisibility` calls `stop()`). The show handler was supposed to replace it. It refuses when `Date.now() - lastCheck` is not greater than 10s, and `schedule()` will not arm another timer because the deadline has passed. Nothing retries until the buyer hides and comes back again.

The 60s poll phase decides whether that happens. A page left open long enough locks onto a 60s grid. The poll that first sees under about 58.5s left schedules `remaining + 1500`. That poll's offset from the deadline is anywhere in that minute, depending on when the page was opened.

Failure a buyer hits.

Deadline 15:00:00. The grid puts a poll at 14:59:55 (`lastCheck`). That arms the grace check for 15:00:01.5. The buyer switches to a wallet at 14:59:56. `document.hidden` clears the grace timer. They pay, the webhook marks the order paid, and they return at 15:00:03. Time since `lastCheck` is 8s, so `onVisibility` does not call `run()`. `nextPollDelay` returns null. No `sync-payment`. The order page still has the unpaid action. The countdown is already expired (`usePaymentCountdown` ticks on show, and a background tab may already have reached zero). `paymentNeedsRenewal` is true. "Buat ulang pembayaran" renders. Its disabled flag is `retryingPayment` only, not `checkingPayment`.

A tap runs `RetryKomercePayment`. For a payment-API VA it retrieves the charge and, while the remote status is still `pending`, cancels that charge and creates another (`closePreviousCharge`). The same button is already on screen when the re-check does run: the silent post and the expired countdown happen on the same visibility event, and the button stays enabled until the buyer actually starts a retry. The post has not returned yet.

The case from the previous review — leave around 14:59:00 (a minute before) and return at 15:00:05 — does re-check. Across page-open times from 40 minutes before the deadline down to 3 minutes before, stepped by 1s (2221 phases), hide at −60s and return at +5s always posted once, and the interval stayed disarmed. The miss is the short round trip that starts after the late poll and ends within 10s of it.

A VA with no `expiry_date` does stop on an open tab. `nextPollDelay(attempt, null, now)` returns a delay while `attempt < 20` and null after that. The timer increments `attempt` before each `run()`, so an open tab makes 20 checks and then stops. Sum of the delays before those 20 checks: 15 + 20 + 30 + 45 + 16×60 = 1070s (17 min 50s). Hiding still clears the timer. Showing still posts on its own 10s rule and does not count toward the 20, so tab switching after the cap keeps posting. The open-tab loop the previous review described is capped.

## 2. Sitemap — later today is excluded

`SitemapController` keeps `scopes('publish')` and adds `where('published_at', '<=', now())`. `scopePublish` is still `whereDate('published_at', '<=', now())` plus `is_visible`, which is why a same-day future time used to be listed. `Product::isPublished()` is `is_visible && published_at && published_at <= now()`, and `ProductController::show` 404s on that. The extra timestamp predicate is the same comparison as `isPublished()`, so a row the query returns is one the product page will render, and a later-today row is in neither.

`StorefrontSeoTest::test_sitemap_lists_published_products_and_enabled_categories_only` travels to 08:00, creates `nanti-siang` at `now()->addHours(4)`, and asserts the loc is absent and `GET /shop/nanti-siang` is 404. That test passed with the rest of the class.

## 3. Photo library add — the reason holds

The implementer's reason holds. `saveQr` in `mobile/components/payment-panel.tsx` writes a PNG under the cache directory and calls `expo-sharing` `shareAsync` (`mimeType: image/png`, `UTI: public.png`), which presents the system share sheet (`UIActivityViewController`). "Save Image" (`UIActivityTypeSaveToCameraRoll`) is an in-process Photos write through `PHPhotoLibrary` on `com.apple.photos.accessIsolation`, and that write is gated by `NSPhotoLibraryAddUsageDescription`. `NSPhotoLibraryUsageDescription` does not cover it. Without the add-only key, iOS either drops "Save Image" from the sheet or, when the save still runs in-process, aborts with `__TCC_CRASHING_DUE_TO_PRIVACY_VIOLATION__` (Readest's July 2026 crash on that queue, and the long-standing UIKit result of invoking the activity with no usage string). OceanMall never calls a photo-library API itself, so a search for one reports the string as unused; the system activity is the use. The string in `Info.plist` and `app.json` matches that action ("menyimpan gambar QRIS ke Foto saat kamu memilih Simpan Gambar"). This was not exercised on a device.

## Failure cases

1. Deadline 15:00:00, poll at 14:59:55 arms 15:00:01.5, buyer hides at 14:59:56 and returns at 15:00:03 after paying. No `sync-payment`. The order page shows "Buat ulang pembayaran" from the unpaid props. Retry of a VA the provider still calls `pending` cancels it and creates a new charge.
2. The same button is enabled on a return that does post, for the whole time until that post returns, because `checkingPayment` disables only "Sudah bayar? Cek status".
3. After the deadline, each show more than 10s after the last check posts again. There is no one-shot. 31 shows at 11s spacing produced 31 posts in the model, and the interval stayed off. The 12/minute route throttle does not stop that rate.

## What holds

- Open tab, null `expiry_date`: 20 checks, then the interval stops (~17 min 50s).
- Leave a minute before the deadline and return 5s after: one check, interval stays off (2221 poll phases).
- Sitemap: `nanti-siang` at 08:00 + 4h is absent, and its page is 404. `StorefrontSeoTest` 4 passed / 32 assertions.
- `NSPhotoLibraryAddUsageDescription` should stay.

REJECT — a tab that returns after the deadline does not get one check. A return within 10s of the late poll gets none, because hiding cancels the grace timer and the 10s guard blocks the replacement, and later returns keep posting with no latch. The stale "Buat ulang pembayaran" control is still what that page offers.
