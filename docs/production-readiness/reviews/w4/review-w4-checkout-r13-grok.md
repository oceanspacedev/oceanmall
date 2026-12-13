# Review w4-checkout round 13 (b293f6d..b9f384d)

**Verdict: ACCEPT**

Head `b9f384d` on `qa/w4-checkout`. No buyer path in this diff confirms or pays a delivery, courier, coupon, or payment method other than the one on screen, and the normal flows called out below are not refused.

Round-12 findings 1 and 2 were missed because the place-order revision check was treated as covering the courier, and the mobile radio was read only after a successful response was assumed to echo the tap. The pick itself was not bound to the page version: a courier chosen on an old address was stored on whatever address was current. The radio was then set to the code the tap asked for (`setSelectedRate(code)`), so a response that had stored a different courier still showed the requested one. Round 13 closes that class.

## What was checked

Courier pick is bound to the checkout the screen showed.

- Web `CheckoutController::saveShippingOption` (around line 461) refuses when `CartCheckout::version()` is not the posted `checkout_revision`. The Vue form sends `props.checkoutRevision` on both the single-courier submit and the per-package submit.
- API `CheckoutController::saveShippingOption` (around line 250) does the same when the client sends `checkout_revision`. Builds that omit it still pick for the address stored now (`writeIfUnchanged` still drops the write if the row moved). The current app sends the revision whenever the payload has one (`shippingOptionBody`).
- `CartCheckout::pickDelivery` writes only while the row is still at the revision that request read, so a quote that finishes after another tab saves an address does not land on that address.

The final step shows the stored receiver and courier, and the order uses that same row.

- Web `confirmation()` is built from the stored address and the stored per-package rates (or the single `shipping_option` when there is no per-package map). Step 3 renders “Dikirim ke” and “Kurir” from that prop. `placeOrder` sends the same `checkoutRevision` and refuses on mismatch inside `CreateOrder`.
- The pay-button total uses the live quote amount. `stillQuoted` drops the pick before render when that amount, driver, carrier, or COD flag no longer matches the stored rate, so the confirmation price and the charged freight are the same figure. `CreateOrder` aborts on a reprice rather than charging the other number. Tax stays inside `cartContext.total`; shipping is added once, and `price_amount` is that sum.
- Mobile `deliveryReview` reads the stored address and, for a split, the stored per-package codes looked up in the quoted rates. Payable is `cart.totals.total + shipping_option.amount`. The split save path stores that amount as the sum of the package rates.

The mobile radio comes from the server.

- `chooseRate` no longer assigns the tapped code. `applyCheckout` sets the radio from `courierSelection` (stored `shipping_option` / `shipping_options_by_shipment`). A 422 reloads the checkout.
- `chooseRateForShipment` paints the tap locally only until every package has a code, then posts and sets `busy`. `canPlace` is false while `busy` is set and while any package is unselected, so that interim radio cannot be paid. The response replaces it with the stored codes.

Payment is per version.

- `CheckoutSession::payment` and `CustomerCheckoutState::payment` return a method only when `PAYMENT_FOR` / `for` equals the current version. A new courier, address, or applied coupon bumps the revision (`pickDelivery` / `forgetDelivery`), so the old method is not offered.
- Web watch on `[checkoutRevision, selectedPaymentMethod]` sets the radio back to the server method. Mobile `paymentSelectionAfter` keeps the local method only while the revision string is unchanged, and otherwise takes `payment.id` from that answer if it is still in `payment_methods`. Place order submits the method the radio shows, with the revision and `expected_total`.
- `unversionedPayment()` is used only in `ConfirmFirstAttempts::adoptLegacyForm`, and only to attach a pre-version card form whose amount, currency, and driver match the live purchase. It is not returned as the selected method. `test_a_method_picked_without_a_checkout_version_is_not_shown_as_picked` covers that. Address, courier, and coupon changes call `dropForm()` before a later return can adopt the form onto a different purchase.

Coupon refusal has no side effect.

- `ApplyCartCoupon` applies and prices inside one transaction. `discountTotal > 0` commits; otherwise it rolls back and the controller does not call `forgetCheckout`. `CouponApplied` has no listeners. Re-applying a coupon that still takes money off commits and then voids the courier, which is the existing cart-change rule, not a refusal. A valid replacement that takes money off commits. One that takes nothing off (below its minimum, no matching product) restores the previous coupon and the previous checkout. Both are covered by `CheckoutShowsWhatItOrdersTest`.

Lock order on PostgreSQL.

- `ApplyCartCoupon` takes `FOR SHARE` on the discount row before `carts` is updated and before line adjustments insert (those inserts take `FOR KEY SHARE` on the same discount, already held more strongly by this transaction).
- `CreateOrder::lockCoupon` takes `FOR UPDATE` on that discount before the checkout row, cart lines, or cart address. If the coupon transaction holds `FOR SHARE`, order placement waits there and holds nothing else yet. If order placement already holds `FOR UPDATE`, the coupon transaction waits on the discount before it locks the cart. Neither waits on a lock the other already holds.
- Address save locks `cart_checkouts` and then the cart address row. The coupon transaction does not touch `cart_checkouts` until after commit (`forgetDelivery` nulls only the delivery columns). Address save does not lock the discount. No cycle between the three.
- SQL is portable: `whereKey` + `sharedLock()`, and the revision bump remains `revision + 1` via the query builder. No JSON-path predicate was added.

Normal flows are not refused by the new check.

- Single tab, reload, COD, split `rates`, zone options with no provider, and guest-cart adoption (adoption still voids the pick, then the reloaded page’s revision is the one a new pick and place-order send) all post the revision the page just rendered.
- Old app builds omit `checkout_revision` and still pick and place against the checkout stored now. The web page always has a revision in props; a missing web revision is refused, which is the bound pick, not a populated checkout page.

## Findings

None.

## Verification

- `php -d memory_limit=1G vendor/bin/phpunit --filter 'CheckoutShowsWhatItOrdersTest|ConfirmBeforeOrderTest|CartCouponTest'` — 34 passed, 447 assertions.
- `php -d memory_limit=1G vendor/bin/phpunit --filter 'KeylessCheckoutTest|PureShopperFlowTest|MultiPackageCheckoutTest|StaleCheckoutStateTest|ExpectedTotalTest|SavedAddressCheckoutTest|StoreWithoutKomerceModuleTest'` — 55 passed, 657 assertions.
- `cd mobile && npm test` — 54 passed.
- No probes left in the tree. Untracked Wayfinder files under `resources/js/actions` and `resources/js/routes` were already there.
