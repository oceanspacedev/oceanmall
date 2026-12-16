# Review of the integrator's resolutions and L2 round 3 (wave 3)

Reviewer: Grok 4.7 (`cursor/grok-4.7`, reasoning_effort high), 2026-12-11. Implementer: Claude Opus 5.5.
PostgreSQL `review_int_phpunit`. Worktrees `candidate` (`e1a8f22`) and `l2-cod-finance` (`e1816df`) left as found.

| Commit | What | Verdict |
|---|---|---|
| candidate `7b051d4` | L2 merge, Store Order `grand_total = $codValue ?? lines + shipping` | ACCEPT |
| candidate `e8aaa1c` | L4 merge, one cart-at-sign-in mechanism | ACCEPT |
| candidate `846a019` | forget the previous web checkout when sign-in switches carts | ACCEPT |
| L2 `5355de9` | no COGS for a cancelled order | CHANGES NEEDED |
| L2 `b56ffbf` | refunded open order: refund wording | ACCEPT |

## 7b051d4

`KomerceDeliveryFulfillment.php` 437-438; `+` binds tighter than `??`, COD 0 stays 0; COD lines repriced
at 399-401 from `allocateCodAmounts()` (514-518, sums to `orders.price_amount`). Probe (3 tests, 42
assertions): prepaid lines 100000 + shipping 18000, quote 108000 → 118000; COD 98000 with quote 999999
→ 98000 = cod_value = repriced lines + shipping; COD where coupon leaves only 18000 shipping → 18000,
line prices 0; two COD parcels 150000 → sum 150000, each parcel consistent; shipping 0 throws at 358
(unchanged). MarkOrderPaid vs VerifyPaymentProof agree (`holdsCapture` 132, refusal 46, `isClosed` 149).
Refund counted once (`RecordOrderRefund.php` 125, report sums Refunded and Partial_Refund only, 308).

## e8aaa1c and 846a019

`CustomerCart.php` 113, 119 (missing/completed/other customer's cart → own open cart), 139 (guest merge
still drops quote, option, plan, payment), 190 (switch forgets `checkout`, `confirm_payment`,
`checkout_cart_id`; mobile quote kept). Same customer, same cart: checkout kept, `CreateOrder.php:91`
still refuses a mismatched plan (acceptable). Other customer's cart: web checkout gone, no cart created
or deleted. `test_web_sign_in_that_switches_carts_voids_the_previous_customers_checkout` passes.

## 5355de9: CHANGES NEEDED

Cancel after goods left: `CancelOrderWithProviders.php:132` releases stock only for unshipped parcels
(`hasShipped()` 172); cpanel cancel (`OrderDetail.php:245`) allows it while Shipped. Probe: shipped
(stock 10 → 9), cancel, full refund 111000 → stock 9, COGS 0, gross profit 0; expected COGS 60000.
Fix: 0 only when cancelled and not shipped; per-parcel cost if split orders must be exact.

## b56ffbf

`VerifyPaymentProof.php` 51-54; message contains "dikembalikan penuh", proof stays pending, one capture;
a cancelled order keeps "sudah dibatalkan".

## Hub action

Integration resolutions accepted: the candidate's L2 and L4 merges no longer block. L2 round 4 started
for 5355de9.
