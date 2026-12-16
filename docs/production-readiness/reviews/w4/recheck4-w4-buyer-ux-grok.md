# Recheck 4: 55a25ec on qa/w4-buyer-ux

Reviewer: grok-4.7 (independent of the implementer). Inspect only. No tracked file in the worktree was changed. The main checkout at `/Users/apriansyahrs/Documents/Code/oceanmall` was not used.

Commit: `55a25ecdcb6969023ea923ac76fae4e63ea3eaec` (HEAD of `/Users/apriansyahrs/Documents/Code/oceanmall-qa-lanes/w4-buyer-ux`), parent `d5142fe`. Prior recheck: `recheck3-w4-buyer-ux-grok.md`, REJECT of `d5142fe`.

Asked: a cancelled in-flight sync must not post the queued check from `onFinish`. Confirm `@inertiajs/core` 3.6.1 passes the `ActiveVisit` into `onFinish` with `cancelled` / `interrupted` already set, both when a new visit cancels the sync and when the buyer navigates. The one-shot cases from rechecks 1–3 must still hold.

## What the commit does

Only `order-show.vue` and `checkout-success.vue`. `onFinish` now takes the visit. It still clears `checkingPayment` and `recheckQueued`, and it calls `syncPayment(true)` only when `recheckQueued && !visit.cancelled && !visit.interrupted`. `usePaymentDeadline.ts` and `payment-deadline.ts` are untouched. Sitemap and `NSPhotoLibraryAddUsageDescription` are untouched.

`node_modules/@inertiajs/core/package.json` and `@inertiajs/vue3/package.json` are both `3.6.1`. The visit path below is `node_modules/@inertiajs/core/dist/index.js` in the worktree.

## Inertia sets the flags before `onFinish`

`getPendingVisit` builds the visit with `cancelled: false` and `interrupted: false`. `router.post` does not pass `async`, and `getPendingVisit` defaults `async` to false, so a sync-payment, a retry, and a `Link` (Vue `async` prop default false) all use the sync stream (`maxConcurrent: 1`, `interruptible: true`).

`visit()` calls `syncRequestStream.interruptInFlight()` before `sendRequest()`. That is `cancel({ interrupted: true })`. `RequestStream.cancel` defaults the omitted `cancelled` to false and shifts the in-flight request into `Request.cancel({ cancelled: false, interrupted: true })`. `Request.cancel` aborts, then `markAsCancelled`, then `fireFinishEvents`. `markAsCancelled` writes `params.cancelled` and `params.interrupted` and only then returns. `RequestParams.onFinish` calls `params.onFinish(params)`. The object the page reads is that same params object (`RequestParams` keeps it by reference when the visit is not a prefetch). The finish callback type is `(visit: ActiveVisit) => void`, and `ActiveVisit` includes both flags.

So a new visit (retry, or "Lihat pesanan" / "Belanja lagi") delivers `onFinish` with `cancelled === false` and `interrupted === true`, still inside the outer `visit()`, before the new request is sent.

Browser back is the other cancel. `handlePopstateEvent` calls `router.cancelAll({ prefetch: false })`, which `cancelInFlight`s the sync stream with `request.cancel({ cancelled: true })`. `interrupted` stays at its default false. `onFinish` then sees `cancelled === true`.

`Request.send`'s `finally` still calls `finish()` after the abort rejects. `finish()` returns immediately when `wasCancelledAtAll()` (`cancelled || interrupted`), and `fireFinishEvents` also returns when `requestHasFinished` is already true. `onFinish` runs once, with the flags set. It does not run again after `markAsFinished`, which is the path that forces both flags back to false.

A request that actually finishes takes that path: `markAsFinished` sets `cancelled` and `interrupted` to false, then `onFinish`. The queued follow-up is still allowed.

## The recheck 3 failure no longer posts

Deadline 15:00:00. Poll at 14:59:55 is in flight (`checkingPayment`, sync stream). Hide at 14:59:56 clears the grace timer. Return at 15:00:03: `lastCheck` is still 14:59:55, so `run()` stamps `lastCheck` to 15:00:03 and `syncPayment(true)` only sets `recheckQueued`. The buyer then taps "Buat ulang pembayaran", or "Lihat pesanan" / "Belanja lagi", before that poll returns.

The new visit interrupts the poll. The poll's `onFinish` sees `interrupted` and does not call `syncPayment`. `recheckQueued` is cleared. `visit()` then sends only the retry or the navigation. `RequestStream.send` is not entered for a second sync, because nothing calls `router.post` from that `onFinish`.

Back does the same with `cancelled` instead of `interrupted`. The queued sync is not posted, and history restore does not start one.

The nested-visit race from recheck 3 (the poll's `onFinish` posting `sync-payment` before the outer `sendRequest`) does not run on these paths.

## Earlier cases still hold

A completed visit is the one that posts. `handle()` applies the page before `finish()` / `onFinish`, and `markAsFinished` clears both flags first. Staying on the page is the recheck 3 case: the 14:59:55 poll's `onFinish` posts one silent `sync-payment` after the 15:00:03 return. Later shows see `lastCheck >= end` and post nothing. `nextPollDelay` is null, so the timer stays off. The open-tab overlap (poll at 14:59:58, grace `run()` only queues, follow-up posts from that poll's `onFinish`) is the same completed-visit path.

Request already finished before the return: `recheckQueued` is false, the return posts once through `run()`, later returns post nothing. The 2221-phase sweep, the 31 shows at 11s, and the open tab whose pre-deadline call finished before the grace timer are unchanged: this commit does not touch the poller, and a finished visit still has both flags false.

Paid before the follow-up: the completed visit's props are already applied when `onFinish` posts. `checkout-success.vue` returns at `if (!canCheckStatus.value)`. `order-show.vue` still posts once; the server answers `already_paid` and does not create a charge. Same as recheck 3.

Manual "Sudah bayar? Cek status" is `syncPayment(false)` / `syncPayment()`. While a check is running, `recheckQueued = recheckQueued || silent` does not set the flag. A completed non-silent visit does not chain. The gap between clearing `checkingPayment` and the follow-up setting it again is still synchronous on the success path.

A new future deadline still resets `attempt` only. An open tab with a null `expiry_date` still stops after 20 checks. Hiding still clears the timer.

The renew control on the order page is still disabled only by `retryingPayment`. That was already true on `d5142fe`. Tapping it no longer also starts `sync-payment`.

## Verdict

The queued check starts after a completed in-flight sync, and it does not start when that sync was interrupted by a retry or a link, or cancelled by back.

ACCEPT
