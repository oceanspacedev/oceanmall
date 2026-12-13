# Recheck 3: d5142fe on qa/w4-buyer-ux

Reviewer: grok-4.7 (independent of the implementer). Inspect only. No tracked file in the worktree was changed. The main checkout at `/Users/apriansyahrs/Documents/Code/oceanmall` was not used.

Commit: `d5142fe90a680093ec0be0fd3df135c3d4f62475` (HEAD of `/Users/apriansyahrs/Documents/Code/oceanmall-qa-lanes/w4-buyer-ux`), parent `d59daf6`. Prior recheck: `recheck2-w4-buyer-ux-grok.md`, REJECT of `d59daf6`.

Asked: a check requested while `syncPayment` is in flight must post once, starting after that request returns. No unbounded loop or burst (route `account.orders.sync-payment` is `throttle:12,1`). Manual button. Page already paid, or gone, before the queued call runs. The one-shot cases from recheck 1 still hold.

## What the commit does

Both pages keep a boolean `recheckQueued`. `syncPayment(true)` while `checkingPayment` is set stores it (`recheckQueued = recheckQueued || silent`). `onFinish` clears the flag and calls `syncPayment(true)`. A non-silent call does not set the flag. `checkout-success.vue` returns first when `canCheckStatus` is false. `order-show.vue` does not. `run()` in `usePaymentDeadline.ts` still stamps `lastCheck` before `check()`, and this commit does not change that file.

A node model of `nextPollDelay` plus that queue (timer, hide, show, finish). It was not written into the repo. Inertia's visit path was read from `node_modules/@inertiajs/core/dist/index.js` in the worktree: `Request.cancel` calls `fireFinishEvents` → `onFinish` synchronously; `visit()` calls `interruptInFlight()` before `sendRequest()`; `RequestStream.send` pushes and sends, and does not refuse a second request after that interrupt has already run.

## 1. Staying on the page: the missed check now starts after the return

Deadline 15:00:00. Poll at 14:59:55 posts and sets `checkingPayment`. Hide at 14:59:56 clears the grace timer. Return at 15:00:03: `lastCheck` (14:59:55) is still before the deadline, so `run()` stamps `lastCheck` to 15:00:03 and calls `syncPayment(true)`. That call only sets `recheckQueued`. When the 14:59:55 request finishes, `onFinish` posts one silent `sync-payment`. The post starts in that `onFinish`, after the return. Shows at 15:00:20 and 15:00:40 see `lastCheck >= end` and post nothing. `nextPollDelay` is null, so the timer stays off.

The same one follow-up covers the open tab. Poll at 14:59:58 with the call still running at 15:00:01.5: the grace `run()` queues, and the follow-up posts when the poll's `onFinish` runs (model: post at deadline+3s for a 5s call). A later show posts nothing.

Request already finished before the return: `recheckQueued` is false, the return posts once through `run()`, later returns post nothing. Across page-open times from 40 minutes before the deadline down to 3 minutes before, step 1s (2221 phases), hide at −60s, return at +5s, inflight 0: 2221/2221 posted once. 0 timers still armed. The +30s return posted 0.

31 shows, 11s apart, after a finished post-deadline check: `lastCheck` is already past the deadline, so `onVisibility` does not call `syncPayment`. 1 post.

No loop on this path. The flag is one boolean, cleared before the follow-up `router.post`. After the deadline the timer is not armed, and a later show does not call `check()`, so nothing sets the flag again during the follow-up. Before the deadline a poll that lands during an in-flight call queues one follow-up, which starts when the current call finishes. With a 30s call and a null deadline the model posted at most 2 times in any minute (2, 2, then 1 per minute) and stopped at attempt 20. Under 12/min. Open tab, null `expiry_date`, calls that finish before the next tick: 20 posts, last at 1070s, then stop.

## 2. Leaving, or tapping renew, runs the queued post anyway

`onFinish` ignores its visit. Inertia uses that same callback when a new visit cancels the in-flight one: `interruptInFlight` → `Request.cancel` → `onFinish`, still inside `visit()`, before the new request is sent.

Deadline 15:00:00. Poll at 14:59:55 in flight. Return at 15:00:03 sets `recheckQueued` and stamps `lastCheck` to 15:00:03. The buyer then taps "Buat ulang pembayaran" on the order page, or "Lihat pesanan" / "Belanja lagi" on the checkout page, before that poll returns (a status read may take the payment timeout, 30s).

`retryPayment` / `Link` starts a visit. That visit cancels the poll and the poll's `onFinish` calls `syncPayment(true)`, which `router.post`s `sync-payment`. The nested visit finds the sync stream empty (the poll was already shifted off) and sends. The outer visit then sends too. Both XHRs are in flight. `RequestStream.send` does not apply `maxConcurrent` on the way in.

On the order page the second request is `retry-payment`. `RetryKomercePayment` takes `Cache::lock('komerce:retry:{id}')` and, while the remote charge is still `pending`, `closePreviousCharge` cancels it and creates another. `SyncOrderPayment::handle` does not take that lock. The queued sync and the retry reconcile and cancel the same charge together. "Buat ulang pembayaran" is still enabled here: its disabled flag is `retryingPayment` only. `checkingPayment` disables only "Sudah bayar? Cek status". That enabled renew control is the one the buyer has on screen once the countdown has expired, which is this return.

On the checkout page the second request is the navigation. The queued sync answers `back()` to the payment page, so the response that lands last can replace the order or shop page they just opened. `checkout-success.vue`'s `canCheckStatus` guard does not stop this: a cancelled visit does not change props, so `canCheckStatus` is still true when `onFinish` runs. Nothing in `onBeforeUnmount` clears `recheckQueued`.

## 3. Paid before the follow-up

A completed visit applies the new props in `response.handle()` before `finish()` / `onFinish`. Vue flushes that update in the microtask queued by the prop write, before the awaited page swap continues, so `onFinish` sees the paid props.

`checkout-success.vue` then hits `if (!canCheckStatus.value) return` and does not post. The flag was already cleared. The paid page stays.

`order-show.vue` has no such guard. The follow-up still `router.post`s. The server returns `already_paid` and flashes success. It does not create a charge. One extra sync, then stop (`active()` is false, so the poller does not arm another tick).

## 4. Manual "Sudah bayar? Cek status"

The button is `:disabled="checkingPayment"`. A click is `syncPayment(false)` on the checkout page and `syncPayment()` on the order page. While a check is running, `recheckQueued = recheckQueued || silent` leaves the flag unchanged, so a non-silent call is not queued. When nothing is in flight the click posts once, `preserveState` false, and `onFinish` does not chain. The gap between `checkingPayment = false` and the follow-up setting it true again is synchronous, so the button does not accept a click between the two posts.

A click does not go through `run()`, so it does not move `lastCheck`. That was already true on `d59daf6`.

## Earlier cases

- Finished request, return at 15:00:03 after the 14:59:55 poll: one post. Later returns: none. 2221 phases, hide −60s, return +5s: one post, timer off.
- 31 shows at 11s after a finished post-deadline check: 1 post.
- Open tab whose pre-deadline call finished before the grace timer: one post at deadline + 1.5s, then stop. Overlap with a 5s call: one post when that call's `onFinish` runs, then stop.
- A new future deadline still resets `attempt` only (`usePaymentDeadline.ts` unchanged) and polls again. One check runs after that deadline.
- Open tab, null `expiry_date`: 20 checks, then stop (~17 min 50s). Tab switches after the cap still use the 10s rule and do not put "Buat ulang pembayaran" up. Same bound as recheck 2.
- Sitemap and `NSPhotoLibraryAddUsageDescription` are untouched.

The renew control staying enabled for the whole status round trip is the one already on `d59daf6`. This commit adds a second in-flight `sync-payment` when that tap, or a link, cancels the check the queue was waiting on.

## Failure case

Deadline 15:00:00, poll at 14:59:55 still in flight, return at 15:00:03 (`recheckQueued`, `lastCheck` 15:00:03). Tap "Buat ulang pembayaran" before the poll returns. `onFinish` posts `sync-payment` and the retry visit posts `retry-payment`. Both run. Retry can cancel a pending VA while the queued sync reconciles it. The same `onFinish` fires the queued sync when "Lihat pesanan" or "Belanja lagi" cancels the poll, and that sync's `back()` can replace the page just opened.

REJECT — Deadline 15:00:00, poll at 14:59:55 in flight, return at 15:00:03 queues the recheck. Tapping "Buat ulang pembayaran" (or leaving via "Lihat pesanan" / "Belanja lagi") cancels that poll and `onFinish` still posts `sync-payment`, in parallel with the retry or the navigation.
