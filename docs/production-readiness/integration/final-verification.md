# Final verification of the integration candidate

**Goal:** run the last end-to-end check of the OceanMall integration candidate on its
production-parity server with all seven lanes merged, run every scenario still marked NOT TESTED,
and record PASS / FAIL with evidence. The run was verification only: no application code was changed.

- Worktree `oceanmall-qa-lanes/candidate`, branch `qa/candidate`.
- App `http://127.0.0.1:8180`, PostgreSQL `oceanmall_candidate`, Redis for sessions, cache and queue.
- Komerce sandbox only.
- Product head: steps 1–3 ran at `b15d47a`. The integrator then merged `47ecf04`, which adds L2
  `8364fee` (it changes `FinanceReportService` only). After that merge every scenario ran, and the
  regression ran again (step 4). The commits after `47ecf04` are this run's specs and evidence.
- Evidence lives in `docs/production-readiness/integration/final/`.
- Each spec is rerunnable with
  `QA_BASE_URL=http://127.0.0.1:8180 npx playwright test -c e2e/readiness/playwright.config.ts integration/<name>`.
- Fixture data comes from `e2e/readiness/integration/fixtures.php`. It refuses to run against any
  database but the local `oceanmall_candidate`.

## Results

| Step / scenario | Result | Command or spec | Evidence |
|---|---|---|---|
| 1 Server to head | PASS | `composer install`, `npm ci`, `npm run build`, `git checkout -- resources/js/actions resources/js/routes`, `php artisan migrate --force` (nothing to migrate), `scripts/qa/services.sh restart`: HTTP 200, queue worker up | `final/step1-services.txt` |
| 2 Lint | PASS | `npm run lint:check`, exit 0 | `final/step2-lint.txt` |
| 2 Storefront e2e | PASS | `PLAYWRIGHT_BASE_URL=http://127.0.0.1:8180 npm run test:e2e`, 24 passed | `final/step2-storefront-e2e.txt` |
| 2 Sandbox coupon orders | PASS (see the prepaid note) | `integration/sandbox-coupon-orders.readiness.ts` (2 passed) plus `docs/production-readiness/integration/tools/komerce-booking.php` | `final/step2-sandbox-coupon-orders.txt`, `sandbox-orders.txt` (section "final verification run") |
| 2 Reconcile | PASS | `php scripts/qa/reconcile.php`: 13 orders, 0 violations | `final/step2-reconcile.txt` |
| 2 Prepaid grand_total vs paid | Recorded | ORD-20261211-000072: paid 198200, Komerce `grand_total` 219000 (+20800) | `final/step2-prepaid-vs-paid.txt`, `sandbox-orders.txt` |
| 3 Staff 2FA, production switches | PASS | `e2e/readiness/integration/staff-2fa.sh` (2 passed) | `final/step3-staff-2fa.txt` |
| 4 Regression on the final head | PASS (1 checker false positive) | lint exit 0; `npx eslint e2e/readiness/integration` exit 0; storefront 24 passed; reconcile 21 orders, 1 flag (see note) | `final/step4-final-head-rerun.txt` |
| L1-032 Change payment method on a pending order | PASS | `integration/l1-032-payment-method.readiness.ts` | `final/l1-032-payment-method.txt` |
| L3-017 Allocation override | PASS (low finding D-FV-003) | `integration/l3-017-allocation-override.readiness.ts` | `final/l3-017-allocation-override.txt` |
| L3-018 Percentage discount | PASS | `integration/l3-018-019-discounts.readiness.ts` | `final/l3-018-percentage-discount.txt` |
| L3-019 Fixed discount | PASS | `integration/l3-018-019-discounts.readiness.ts` | `final/l3-019-fixed-discount.txt` |
| L3-025 Carriers and zones | PASS | `integration/l3-025-026-commerce-switches.readiness.ts` | `final/l3-025-carriers-zones.txt` |
| L3-026 Payment switches and provider | PASS | `integration/l3-025-026-commerce-switches.readiness.ts` | `final/l3-026-payment-switches.txt` |
| L3-027 PPN inclusive / exclusive | **FAIL** (D-FV-001 medium; D-L3-011 still open) | `integration/l3-027-tax-modes.readiness.ts` | `final/l3-027-tax-modes.txt` |
| L3-028 Legal pages | PASS (owner config item) | `integration/l3-028-legal.readiness.ts` | `final/l3-028-legal.txt` |
| L3-029 Customers | **FAIL** (D-FV-002 high) | `integration/l3-029-customers.readiness.ts` | `final/l3-029-customers.txt` |
| L3-030 Reviews | PASS | `integration/l3-030-reviews.readiness.ts` | `final/l3-030-reviews.txt` |
| L3-031 Dashboard | PASS | `integration/l3-031-dashboard.readiness.ts` with `integration/dashboard-sql.php` | `final/l3-031-dashboard.txt` |
| L3-032 CSA inert without keys | PASS | `integration/l3-032-csa-inert.readiness.ts` | `final/l3-032-csa-inert.txt` |

## Defects

### D-FV-001 (medium): an exclusive-tax checkout labels its tax-included total "belum pajak"

- **What:** with the tax zone set to PPN-exclusive, the web checkout summary reads
  `Total belum pajak Rp 134.210`. That figure already includes the Rp 12.210 tax: 111.000 + 12.210
  + 11.000 shipping. The customer is told tax will still be added on top of an amount that already
  carries it. The money is correct; only the label is wrong.
- **Where:** `resources/js/pages/shop/checkout.vue:1548` and `:1750` render `Total {{ taxLabel }}`.
  `taxLabel` describes how prices are entered ("termasuk pajak" / "belum pajak"), not the total.
- **Repro:**
  1. In /cpanel/setting/taxes, set the Indonesia zone to exclusive.
  2. Put a 111000 product in the cart.
  3. Open /checkout with a Jakarta address and pick J&T EZ.
  4. The summary shows `Pajak Rp 12.210` and `Total belum pajak Rp 134.210`.
- **Related, still open as D-L3-011 (needs operator):** before an address exists, the API cart under
  the exclusive zone reports `tax 0, tax_inclusive: true, total 111000`. The flag is inferred in
  `app/Support/CustomerCatalogPresenter.php:105` from `subtotal - discount == total`, not
  read from the zone. The addressed API checkout is correct (`tax 12210, tax_inclusive false,
  total 123210`).
- **Order correctness:** ORD-20261212-000079 stores `price_amount 132210` = 123210 + 9000 shipping,
  and its Komerce invoice is for 132210. The zone was restored to inclusive afterwards.

### D-FV-002 (high): anonymizing a customer leaves their web session signed in under Redis sessions

- **What:** after staff anonymize a customer in /cpanel, the customer's API token is revoked (401)
  and the old email no longer logs in (422). But the browser session that was already open still
  opens `/account/orders` (200). README.md:54 names `SESSION_DRIVER=redis` as the production
  stack.
- **Where:** `app/Models/User.php:56-74` (`User::booted`) deletes sessions only when
  `config('session.driver') === 'database'`, so Redis sessions are never revoked. Suspension goes
  through the same path, so it is expected to leak the same way. That is inferred and was not run.
- **Repro:**
  1. Create a customer in /cpanel/customers/create.
  2. Sign them in on the web and keep the cookie.
  3. Click "Anonimkan" in /cpanel/customers/{id}/show.
  4. Reuse the old cookie on `GET /account/orders`: it answers 200, while `GET /api/v1/auth/me`
     with the old token answers 401.
- **Severity reason:** account access survives an action whose purpose is to cut it off, and it
  holds on the production session driver.

### D-FV-003 (low): the HTTP override endpoint drops the reason

- **What:** `POST /cpanel/orders/{order}/fulfillment/override-allocation` with `reason` writes an
  audit row whose `payload.reason` is empty. The cpanel card stores its reason.
- **Where:** `app/Http/Controllers/Cpanel/OverrideAllocationController.php` neither validates nor
  passes `reason` to `OverrideAllocation::handle()`, whose fourth argument takes it.
- **Repro:** POST `{moves:[...], reason:"x"}` as an administrator and get 204. The
  `allocation_override_logs` row has no reason (`final/l3-017-allocation-override.txt`, "audit rows
  after HTTP").

## Scenario notes

- **L1-032:** there is no change-of-method feature, and nothing lets one in sideways.
  - API: `PATCH /api/v1/orders/{n}` answers 405. PUT and POST to `.../payment-method` answer 404.
  - Retry naming another method: 422 on the API, 302 on the web.
  - `payment_method_id` stays 3 throughout.
  - The account order page offers no method switch.
  - Q-L1-2 (cancel and reorder, L1-019) stays the workaround.
- **L3-017:**
  - Setup: order ORD-20261212-000084 for 2 units ships from WH1 Cirebon. WH2 Jakarta holds 1.
  - Short stock: moving 2 units is refused with 422 "does not have enough stock".
  - Two managers are refused with 302 to `/cpanel/forbidden`. Shopper turns every 403 under /cpanel
    into that redirect (`vendor/shopper/framework/src/ShopperServiceProvider.php:136`).
    - One holds the role only.
    - The other also has `access_dashboard` and the order permissions but not
      `orders.override_allocation`. That one opens the order (200) but sees no override card.
  - After WH2 was topped up, the admin POST answers 204:
    - The shipment moved to WH2 (SPX STD 7700, was 8900).
    - Stock: WH1 3 → 5, WH2 5 → 3.
    - `price_amount` stays 308900, because a pending invoice freezes the total. The order records
      `allocation_shipping_variance {old 8900, new 7700, variance -1200}`.
  - The cpanel card moved it back with a reason. The reason and the actor (admin@oceanmall.test)
    are on /cpanel/orders/allocation-logs.
  - Refusals after the move back:
    - With an AWB: 422 "before AWB or tracking number is assigned".
    - With status `label_created`: 422 "before shipment labels are created".
  - The order was then cancelled and its stock restored.
  - An earlier attempt, ORD-20261212-000083, stopped at the first manager check (it asserted 403
    before the redirect was understood). It is left pending with its sandbox invoice on a throwaway
    product.
- **L3-018:**
  - 15% of 123457 = 18518.55, charged as 18519 on the web cart, web checkout, API cart and API
    checkout.
  - ORD-20261212-000078: `price_amount 113938` = 123457 − 18519 + 9000.
  - `total_use` went 1, then 0 after the unpaid cancel.
  - `discount_id` was cleared and `metadata.released_discount_id` = 4.
- **L3-019:**
  - The code was created with value 25000 and is stored as 25000.
  - A 100000 cart gets 25000 off.
  - A 10000 cart is capped at 10000, total 0, on web and API.
- **L3-025:**
  - Switching Lion Parcel (RajaOngkir row) off removes it from the quotes and the footer, and
    switching it on restores both.
  - The zone option "FV Kurir Toko" (12345) is quoted when the shipping provider is `none`.
  - Provider, carrier and zone option were restored.
- **L3-026:**
  - Switching BRI VA off hides it on the API, web checkout and footer.
  - Provider `none` leaves only `manual:cod`.
  - Switching back to komerce and BRI on restores the list.
  - The setting row was deleted again, so the store is back on auto-selection.
- **L3-028:**
  - All four public routes answer 200 locally.
  - Owner items, not run as defects:
    - The cpanel legal editor saves to `sh_legals`, but the public pages render
      `mobile/lib/legal-content.json`, so cpanel edits never appear.
    - `LegalContent::publishable()` is false because no support contact is set. Outside local,
      `/legal/*` and `/bantuan` answer 404, and `/hapus-akun` needs the contact, until the owner
      sets one.
- **L3-030:**
  - The delivered-order precondition is fixture data, because the sandbox cannot deliver a parcel.
  - The PDP review is hidden on the PDP and API until it is approved, then shown.
  - A second buyer's report hides it again and appears in ReviewDetail.
  - Clearing the reports and approving again shows it.
- **L3-031:**
  - These match a raw-SQL recomputation (`dashboard-sql.php`) to the rupiah:
    - every stat card for 7d / 30d / mtd / ytd, margin included
    - the chart total
    - the top 6 products
    - the 8 most recent orders
    - the alerts [12, 1, 10, 0]
  - A manager without `finance.view_dashboard` reaches /cpanel/dashboard without finance widgets.
    /cpanel/reports/finance and its export redirect to `/cpanel/forbidden`.
  - The figures include this run's fixture orders 825249, 596594 and 767174 (L3-030 preconditions,
    completed and paid).
- **L3-032:**
  - With empty `csa.base_url` and `csa.secret_key`, the page shows "Belum Dikonfigurasi (.env)" and
    no sync button. A forced `syncPendingNow` answers with a warning. The mapping saves.
  - `csa:status` and `csa:sync-pending` run and change nothing.
  - OrderPaid on 075 and the cancel of 076 left 0 sync records, 0 queued jobs and no new failed
    jobs.
  - The `csa_settings` row was removed again.

## Other observations

- **Prepaid booking value:** prepaid ORD-20261211-000072 is booked by Komerce at `grand_total`
  219000, while the customer paid 198200. That is the undiscounted lines plus shipping, as in
  candidate.md (D-L1-003 by design). Whether to reprice it is an open owner decision.
- **COD booking:** COD ORD-20261211-000073 is booked at exactly 198200 = `cod_value`. Its pickup
  answered "item status failed" with no AWB, as lane L2 saw on the sandbox. Its `shipping_status`
  reads `shipped` because a labelled parcel counts as shipped (known, D-L2-010).
- **Reconcile checker gap:** `scripts/qa/reconcile.php:124` checks `price = items - discounts +
  shipping` and assumes prices include tax. It therefore flags every PPN-exclusive order. On the
  final head it flagged only ORD-20261212-000079, which is correct:
  111000 + 12210 tax + 9000 = 132210. The checker was not changed here.
- **State restored:**
  - `active_payment_provider` and `active_shipping_provider` have no row (auto-selection, komerce
    both).
  - The tax zone is inclusive.
  - Carriers enabled: manual, jnt, jne, ide, lion, sap, spx, as found.
  - BRI VA is on, and no FV zone option is left.
  - The FV discount codes are switched off.
  - There is no `csa_settings` row, and `.env` was restored with the same hash after step 3.
  - Every throwaway staff user was deleted.
- **Orders this run created:**
  - Step 2: 072 (paid), 073 (COD, pending).
  - Cancelled: 074, 076, 077, 078, 079, 084.
  - 075: paid through `komerce:simulate-payment` for L3-032.
  - Fixture completed orders: 825249, 596594, 767174.
  - 083: pending, see L3-017.
