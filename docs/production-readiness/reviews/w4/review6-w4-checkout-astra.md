# Checkout re-check, round 6

Reviewed `988af4c..6bd932a` at `6bd932a56e77307aa7e4aaa659fb59b67ef4530d`. Both round-5 blockers are fixed. One remaining delivery defect is reachable on the live checkout paths with Stripe off.

## Blocker: regular checkout sells a withdrawn provider courier

A buyer selected JNE for Rp100.000 of goods and loaded the final checkout review. Staff then switched off the JNE carrier. Without reloading the page, the buyer placed an ordinary manual-payment order for the displayed total. **The storefront created one order and one shipment assigned to the disabled carrier; the mobile API returned 201 with the same persisted outcome.** This also happened when staff left JNE enabled globally but removed it from the destination's still-enabled zone. No race, modified cart, forged rate, live credentials, or card was necessary.

| Shipping plan | Web and API result on both SQLite and PostgreSQL 17.12 |
| --- | --- |
| Starter, RajaOngkir Cost | Rp118.000 order; shipment references the withdrawn JNE carrier row and `jne:REG` (Rp18.000 delivery). |
| Komerce Delivery | Rp112.000 order; shipment references the withdrawn JNE carrier row and `jne:JNEFlat` (Rp12.000 delivery). |

Each engine gave four successful unchanged-carrier controls, and twelve wrong ordinary placements (two plans, two surfaces, three staff actions: disable JNE, remove just JNE from the zone, leave only the store courier in the zone). The mobile request included the exact `expected_total`; a separate run with the legacy request omitting it had the same disable result. This proves the delivery promise recorded on the order, not an actual payment collection or pickup. Provider HTTP was faked.

**Why:** Checkout refresh revalidates the quote; the placement handlers do not refresh that page. Both call the shared writer (`app/Http/Controllers/Shop/CheckoutController.php:720-721`, `app/Http/Controllers/Api/V1/CheckoutController.php:405-406`, `app/Actions/CreateOrder.php:111-120`). `coverPlan()` checks the provider switch, not the individual carrier; `storeOptionsOffered()` now checks the zone but skips every non-manual rate before checking the carrier (`app/Actions/Checkout/SelectedShipmentRates.php:118-124,139-158`). This gap predates round 6. The country fix closes one part of it.

**Fix:** For every package whose selected quote identifies a local carrier, verify at the shared writer that this carrier is still enabled and serves the resolved zone. Reject a withdrawn carrier before creating the order, reserving stock, or initiating payment. This doesn't require a provider re-quote; preserve the existing policy for provider quotes with no local carrier ID. Keep positive controls for an eligible carrier and tests for both disabling and detaching one, after the last checkout refresh.

Evidence: `storefront-probe/Round6CourierReviewTest.php` and `storefront-probe/r6-reviewed-{sqlite,pg}.log`. The rows give HTTP status, order count, amount, parcel carrier/service, and parcel/fixture carrier IDs.

## Conditions before enabling Stripe

- Disabling JNE after card preparation also reproduced the suspected defect: one **Paid Rp112.000** order, a JNE shipment, and zero refund calls on both engines. The shared writer fix should make that return reverse the payment once instead. Card and OrderPaid listeners were faked; this is not evidence of a live Stripe capture or physical pickup.
- Keep a reconciliation procedure for a buyer who never returns, or a reversal claim with neither an order nor a confirmed refund. Reconcile old references first if this flow was previously enabled. A change of destination vocabulary may conservatively refuse the old purchase; that is preferable to assigning its funds to a different delivery.

## Regression evidence

- Round 5, unchanged: 10/10 tests, 80 assertions per engine. Turning off the zone or removing its country refused the card return and refunded the quoted amount. Reselecting the identical saved address with obsolete provider metadata now kept the purchase. The new round-6 tests also distinguished a genuine district or pin change.
- Round 4, unchanged: 8/8, 60 assertions per engine. All five changed test files: 38/38, 423 assertions per engine.
- Earlier scratch probes: initial 4/7, round 1 8/10, rounds 2-3 16/35. The same named assertions/errors as round 5 remained on both engines, including probes that assert the old bad outcome and obsolete phone/response fixtures. No newly failing case in those groups. Logs: `storefront-probe/r6-{base,1,23,4,5delivery,5purchase,changed}-{sqlite,pg}.log`.
- PostgreSQL was the requested `oceanmall_candidate_phpunit` on port 54329, using test rollback transactions without resetting the database. SQLite was in memory. No tracked file was changed; the review probe and evidence are scratch files.
- Payment-race model: TLC found all 15 code guards. The default run exited 1: all 12 rules held for Payment API (232,321 states) and manual transfer (3,600); QRISLY alone violated `NoChargeForClosedOrder`. Its original QR settles, staff refund the order, and the in-flight retry opens another QR remotely. This is the documented D-L6-04 baseline, not a round-6 regression. Mutation run exited 0, 18/18 caught. Neither model covers carrier eligibility or confirm-first cards. See `storefront-probe/r6-model.log` and `storefront-probe/r6-mutants.log`.

REJECT
