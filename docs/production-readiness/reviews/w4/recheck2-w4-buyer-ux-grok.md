# Recheck 2: d59daf6 on qa/w4-buyer-ux

Reviewer: grok-4.7 (independent of the implementer). Inspect only. No tracked file in the worktree was changed. The main checkout at `/Users/apriansyahrs/Documents/Code/oceanmall` was not used.

Commit: `d59daf662ac67c5e980b2461a004ba24257b12d6` (HEAD of `/Users/apriansyahrs/Documents/Code/oceanmall-qa-lanes/w4-buyer-ux`). Prior recheck: `recheck-w4-buyer-ux-grok.md`, REJECT of `791c6e6`. Sitemap and `NSPhotoLibraryAddUsageDescription` stay accepted; this commit does not touch them.

Asked: past the deadline, `onVisibility` checks only while `lastCheck < end`. Replay every case from the previous recheck, plus a check skipped by `syncPayment`'s `checkingPayment` guard while `lastCheck` was still set, a deadline that changes, and no deadline.

## Model

A node model of `nextPollDelay` plus `usePaymentStatusPolling` (timer, hide, show, `watch(deadline)` resetting `attempt` only) and `syncPayment`'s guard. `run()` sets `lastCheck = now` and then calls `check()`. `check()` posts only when `checkingPayment` is false, then holds that flag for `inflightMs`. It was not written into the repo.

`paymentHttp()` uses `timeout()` (`KOMERCE_TIMEOUT`, default 30). `PaymentClient::getStatus` remembers the provider body for 3 seconds per payment reference.

## 1. The finished-request return is one check. An in-flight check burns it.

`onVisibility`, once `now >= end`, sets `due` to `lastCheck < end`. Hiding still calls `stop()`, so the grace timer (`remaining + 1500`) is still cleared. A show whose previous `run()` has already finished does post, and a later show does not.

| Case | Result |
|---|---|
| Deadline 15:00:00, poll at 14:59:55 arms 15:00:01.5, hide at 14:59:56, return at 15:00:03, inflight 1s (call already finished) | 1 post at 15:00:03. Two later returns: 0. Timer stays off |
| Same timeline, inflight 0, across page-open times from 40 minutes before the deadline down to 3 minutes before, step 1s (2221 phases), hide at −60s, return at +5s | 2221/2221 posted once. 0 timers still armed. The +30s return posted 0 |
| 31 shows, 11s apart, starting 5s after the deadline, inflight 0, grace already cancelled | 1 post, then 30 shows post nothing |
| Open tab, poll at 14:59:58, inflight 1s | Grace posts at 15:00:01.5, then the interval stays off |

That closes the previous miss and the unbounded later posts only when `syncPayment` actually posts.

`run()` records the check before `syncPayment` looks at `checkingPayment`. On `order-show.vue` and `checkout-success.vue` the guard returns immediately and posts nothing. `lastCheck` is already `now`, which is past the deadline, so the one-shot is spent.

Failure a buyer hits.

Deadline 15:00:00. The 60s grid puts a poll at 14:59:55. That `run()` sets `lastCheck` to 14:59:55, `syncPayment(true)` sets `checkingPayment` and posts. `schedule` arms 15:00:01.5. The buyer switches to a wallet at 14:59:56 (`stop()` clears that timer) and pays. They return at 15:00:03 while the 14:59:55 call is still in flight. A status read is allowed to take up to the 30s payment timeout, so an 8s call is inside it. `due` is true because `lastCheck` (14:59:55) is still before 15:00:00. `run()` sets `lastCheck` to 15:00:03 and `syncPayment` returns without posting. The model: 0 posts at or after the deadline, 1 skip at 15:00:03, `lastCheck` 15:00:03. A return at 15:00:20 and another at 15:00:40 post nothing, because `lastCheck < end` is now false. The in-flight call left before the payment. `SyncOrderPayment` refreshes the order and, while it is still unpaid locally, reconciles that earlier provider read. The page keeps the unpaid action. The countdown is expired. "Buat ulang pembayaran" stays up.

On `791c6e6` this return was inside the 10s guard, so it left `lastCheck` at 14:59:55. A later return, more than 10s after that poll, still posted. `d59daf6` spends the latch on the skipped call, so the later return does not.

The same stamp happens with the tab left open. Poll at 14:59:58 (remaining 2s) arms the grace check for 15:00:01.5. With inflight 5s that call is still running at 15:00:01.5. The timer callback increments `attempt`, `run()` sets `lastCheck` to 15:00:01.5, and `syncPayment` returns. `nextPollDelay` is null. The model: 0 posts at or after the deadline. A later show posts nothing. Across the same 2221 open-tab phases with inflight 5s, the grace check posted in 2110 and was skipped in 111 (the opens whose last poll falls in the last 3s of the minute: inflight 5s covers a poll that is less than 3.5s before the deadline). A call that runs to the 30s timeout covers any last poll in the final 28.5s.

A click on "Sudah bayar? Cek status" does not go through `run()`, so it leaves `lastCheck` at the poll time. It does set `checkingPayment`. Hide at 14:59:58 while the 14:59:55 poll is still in flight, return at 15:00:01: the click is skipped, and the show's `run()` sets `lastCheck` to 15:00:01 and skips too. The +20s return posts nothing.

## 2. A return that does post still offers a new payment until the response

Unchanged from the previous recheck, and still what the order page renders. `usePaymentCountdown` is registered before `usePaymentStatusPolling`, so the visibility tick marks the countdown expired in the same turn the post starts. `paymentNeedsRenewal` becomes true. "Sudah bayar? Cek status" is disabled by `checkingPayment`. "Buat ulang pembayaran" is disabled by `retryingPayment` only. A tap posts `retry-payment` while `sync-payment` has not returned. `RetryKomercePayment::closePreviousCharge` for a payment-API VA retrieves the charge and, while the remote status is `pending`, cancels it and creates another. A remote `captured` refuses. The enabled button is the offer, for the whole round trip, from the unpaid props.

`PaymentClient::getStatus` also caches that body for 3 seconds (already on `791c6e6`). The grace post is 1.5s after the deadline. When the last poll is inside the final 1.5s, the grace sync is a cache hit of the pre-deadline pending read. `lastCheck` is then past the deadline, so a later return does not ask again. That cache used to be escaped by the next show more than 10s later.

## 3. A new deadline starts over. No deadline still caps only the open tab.

`watch(deadline)` sets `attempt = 0` and calls `schedule()`. It does not clear `lastCheck`. A later deadline is after any `lastCheck` already stored (`lastCheck` is a past `Date.now()`, and a future expiry is greater than now), so `lastCheck < end` is true again.

- Real post-deadline check, then the deadline moves 24h ahead: polling resumes (first delay 15s, `attempt` 0). One check lands at or after the new deadline. A show 30s after that adds none.
- Hidden across the old deadline, deadline replaced with +1h, show 30s after the old deadline: one show-check under the 10s rule (still before the new deadline), and the interval is armed again.

No `expiry_date`: an open tab makes 20 checks and stops. Check times 15, 35, 65, 110, then every 60s through 1070s. Sum of the delays before those 20 checks is 1070s. `nextPollDelay(20, null, now)` is null. Hiding still clears the timer. Showing uses `now - lastCheck > 10_000` and does not increment `attempt`. After the cap, 31 shows at 11s spacing produced 31 posts. `attempt` stayed 20. A null deadline leaves the countdown null, so `paymentNeedsRenewal` stays false unless the action has no payload. Those posts do not put "Buat ulang pembayaran" on the page. Same bound as the previous recheck.

## Failure cases

1. Deadline 15:00:00, poll at 14:59:55, hide at 14:59:56, return at 15:00:03 while that `sync-payment` is still in flight. `run()` sets `lastCheck` to 15:00:03 and `syncPayment` posts nothing. Returns at 15:00:20 and 15:00:40 post nothing. The order page still shows "Buat ulang pembayaran" from the unpaid props. The same stamp hits an open tab: poll at 14:59:58, grace at 15:00:01.5 skipped when the call lasts 5s (111 of 2221 phases).
2. A return whose check does post leaves "Buat ulang pembayaran" enabled until `onFinish`, because only `retryingPayment` disables it. A payment-API VA the provider still calls `pending` is cancelled and replaced.

## What holds

- Request already finished: return at 15:00:03 after the 14:59:55 poll posts once. Later returns post nothing. 2221 phases, hide at −60s, return at +5s: one post, interval stays off.
- 31 shows at 11s after a finished post-deadline check: 1 post.
- Open tab whose pre-deadline call finished before the grace timer: one post at deadline + 1.5s, then stop.
- A new future deadline resets `attempt` and polls again. One check runs after that deadline.
- Open tab, null `expiry_date`: 20 checks, then stop (~17 min 50s).
- Sitemap and the photo-library add reason stay as previously accepted.

REJECT — Deadline 15:00:00, poll at 14:59:55 starts `sync-payment`, the buyer hides at 14:59:56 and returns at 15:00:03 while that call is still in flight. `run()` sets `lastCheck` to 15:00:03 and `syncPayment` returns on `checkingPayment`, so nothing is posted. A later return does not check, and the order page still shows "Buat ulang pembayaran".
