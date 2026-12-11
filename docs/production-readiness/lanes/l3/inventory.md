# Lane L3 Inventory — Catalog, Inventory, Promotions, Admin Ops, Roles & Permissions

Mapped from the live codebase at branch `qa/l3-admin-catalog` (base `df0316d`).

## 1. Roles, Permissions, and Staff 2FA

### Seeded Roles (`config/shopper/admin.php:58-62`)
- `administrator` (`can_be_removed=0`): granted all 74 permissions (68 Shopper CRUD/system permissions + 6 OceanMall granular permissions from `database/seeders/GranularPermissionsSeeder.php:18-49`).
- `manager` (`can_be_removed=0`): seeded with 0 permissions by default; satisfies `User::isManager()` (`vendor/shopper/framework/src/Traits/InteractsWithShopper.php:51-54`) and `canAccessDashboard()` (`:56-61`), so a bare manager reaches `/cpanel/dashboard` and `/cpanel/profile` only until permissions are granted.
- `user` (`can_be_removed=0`): storefront customer role (0 permissions). Blocked from `/cpanel/*`.

### Granular OceanMall Permissions & Gates (`app/Providers/AppServiceProvider.php:357-402`)
| Gate | Allowed when |
|---|---|
| `override-allocation` | `isAdmin()` or `orders.override_allocation` |
| `manage-order-fulfillment` | `isAdmin()` or `orders.fulfill` |
| `finance-dashboard` | `isAdmin()` or `finance.view_dashboard` |
| `orders-mark-paid` | `isAdmin()` or `orders.mark_paid` |
| `orders-cancel` | `isAdmin()` or `orders.cancel` |
| `orders-refund` | `isAdmin()` or `orders.refund` |
| `print-shipment-label` | `isAdmin()` or `orders.fulfill` or `read_orders` or `browse_orders` |

### Access Boundaries & Staff Middleware
- `App\Http\Middleware\EnsureCpanelIsStaffOnly` (`app/Http/Middleware/EnsureCpanelIsStaffOnly.php:16-64`, appended to `web` in `bootstrap/app.php:48`): blocks non-staff or suspended users on `/cpanel` & `/cpanel/*` (403 JSON or redirect to `dashboard`). `userIsStaff` requires `!isSuspended()` and (`isAdmin()` or `isManager()` or `hasPermissionTo('access_dashboard')`).
- `App\Http\Middleware\DispatchShopperForStaffOnly` (`app/Http/Middleware/DispatchShopperForStaffOnly.php:19-35`, bound to `DispatchShopper` in `AppServiceProvider.php:92`): runs on Shopper routes + Livewire updates (`X-Livewire` -> 403 JSON for non-staff / demoted / suspended staff).
- `App\Http\Responses\CpanelStaffLoginResponse` (`app/Http/Responses/CpanelStaffLoginResponse.php:13-50`): rejects login at `/cpanel/login` for suspended accounts or non-staff accounts (`ValidationException` on `data.email`).
- `Shopper\Http\Middleware\Dashboard` (`vendor/shopper/framework/src/Http/Middleware/Dashboard.php:13-32`): requires `$user->canAccessDashboard()`.
- `App\Http\Middleware\EnsureStaffHasTwoFactor` (`app/Http/Middleware/EnsureStaffHasTwoFactor.php:17-55`, registered on Shopper admin routes and Livewire persistent middleware in `AppServiceProvider.php:171-174`): when `config('shopper.auth.require_two_factor')` (`SHOPPER_REQUIRE_TWO_FACTOR`, default `true` in production) is enabled, redirects staff without `store_two_factor_secret` or `two_factor_confirmed_at` to `shopper.profile`.
  - **Audit hotspots to test:**
    1. `EnsureStaffHasTwoFactor.php:39-41` exempts `X-Livewire` header on any route and `livewire.*` without checking if the target Livewire component is the 2FA setup component.
    2. Custom `/cpanel/*` controller routes in `routes/web.php:186-208` (`finance/export`, `orders/{order}/invoice`, `override-allocation`, `pick-list`, `packing-slip`, `bulk-labels`, `label`, `payment-proofs`, `returns/evidence`) use `web, auth, verified` middleware without `EnsureStaffHasTwoFactor`.
    3. `App\Livewire\Shopper\Pages\Settings\TeamIndex.php:60-105` uses `authorize('access_setting')` + `visible(isAdmin())` on `toggle_suspend` and `delete`; verify whether a manager with `access_setting` can invoke those actions server-side.
    4. `App\Livewire\Shopper\Pages\Settings\TeamRoles.php:23-38` and `App\Livewire\Shopper\Settings\TeamPermissions.php:12-59` protect only the `administrator` role from non-admins; check whether a manager with `access_setting` can escalate privileges on their own `manager` role, edit/delete the `user` role, or delete protected roles.
    5. `vendor/shopper/framework/routes/admin/setting.php:17` registers `cpanel/setting/analytics` with `config('shopper.components.setting.pages.analytics')`, which is missing from `config/components/setting.php`.

### Permission Matrix Summary (Shopper + OceanMall)
- **Catalog:** `browse/read/edit/add/delete` for `products`, `product_variants`, `brands`, `categories`, `collections`, `attributes`, `tags`, `suppliers`, `reviews`.
- **Inventory Locations:** `browse/read/edit/add/delete_inventories`.
- **Customers:** `browse/read/edit/add/delete_customers` (`delete_customers` gates `anonymizeAction` on `Customers\Show`).
- **Discounts:** `browse/read/edit/add/delete_discounts`.
- **Orders & Ops:** `browse_orders`, `read_orders`, `edit_orders`, `add_orders`, `delete_orders`, plus granular `orders.mark_paid`, `orders.cancel`, `orders.refund`, `orders.fulfill`, `orders.override_allocation`.
- **Finance:** `finance.view_dashboard` -> `StatCards`, `RevenueChart`, `TopSellingProducts`, `/cpanel/reports/finance`, `/cpanel/reports/finance/export`.
- **Settings & Team:** `access_setting` (General, Carriers, Payment Methods, Zones, Taxes, Currencies, Legal, Create/Edit Roles & Team Members), `view_users` (`TeamIndex`, `TeamRoles` view).
- **CSA Integration:** view `/cpanel/integrations/csa` requires `isAdmin() || finance-dashboard || browse_orders`; sync requires `isAdmin() || finance-dashboard || manage-order-fulfillment`; config save requires `isAdmin() || finance-dashboard`.

## 2. Catalog, Pricing (IDR), & Storefront/Cart/API Visibility

- **Models & Cost Hiding:** `App\Models\Price` (`app/Models/Price.php:18-22`) sets `$hidden = ['cost_amount']`. `App\Traits\HasProductPricing::prices()` (`app/Traits/HasProductPricing.php:20-23`) binds `Product` and `ProductVariant` to `App\Models\Price`. IDR is zero-decimal via `patches/shopper-core-idr-zero-decimal.patch`.
- **Storefront Web:**
  - `HomeController` (`app/Http/Controllers/Shop/HomeController.php:17-91`), `ProductController::index/show` (`app/Http/Controllers/Shop/ProductController.php:20-186`), `SearchController` (`app/Http/Controllers/Shop/SearchController.php:16-49`), `CategoryController` (`app/Http/Controllers/Shop/CategoryController.php:16-52`), `CollectionController` (`app/Http/Controllers/Shop/CollectionController.php:16-42`) all filter by `scopes('publish')` (`is_visible = true` and `published_at <= now()`).
  - Unpublished product -> 404 on `/shop/{slug}`, omitted from `/shop`, `/search`, `/categories/{slug}`, `/collections/{slug}`, related products, and `/api/v1/catalog/*`.
- **API v1:** `App\Http\Controllers\Api\V1\CatalogController` (`app/Http/Controllers/Api/V1/CatalogController.php:30-555`) + `App\Support\CustomerCatalogPresenter` (`app/Support/CustomerCatalogPresenter.php:13-196`) return explicit DTO arrays without `cost_amount`.
- **Cart & Checkout Guards:**
  - `AddToCart` (`app/Actions/Cart/AddToCart.php:20-48`) and API `CartController::add` (`app/Http/Controllers/Api/V1/CartController.php:55-119`) reject unpublished products (404), missing variant selection, external products, missing or `<= 0` price (`Harga produk belum tersedia.`), max line qty (`10`), and insufficient stock (`InsufficientStockException`).
  - `CreateOrder::validateAndRefreshCartLines` (`app/Actions/CreateOrder.php:605-658`) rejects trashed, unpublished, future-published, or zero-priced items already in an existing cart (422) and refreshes changed live prices.
  - **Audit hotspot:** Check what `/cart` and `/api/v1/cart` display when an item already in cart is unpublished or its price is deleted/zeroed, and whether `CartController::index` or `CartController::update` silently allows updating qty on an unpublished product!

## 3. Inventory, Multi-Warehouse, & Allocation Override

- **Locations (`InventoryForm`):** `app/Livewire/Shopper/InventoryForm.php:26-81` adds `shipping_origins.{driver}` (saved to `inventory_shipping_origins` via `InventoryObserver`) plus `latitude` and `longitude`. Seeded warehouse `OceanMall Cirebon` (`id=1`, `rajaongkir=17248`) has `latitude=null, longitude=null` (known D-006; required for Komerce Delivery quotes).
- **Stock Adjustments & History:**
  - Simple products: `App\Livewire\Shopper\Products\Inventory` (`app/Livewire/Shopper/Products/Inventory.php:20-146`) requires `edit_products`, non-zero quantity, non-empty reason, blocks negative stock when `!allow_backorder`, records `InventoryHistory` with `user_id` and `description`.
  - Variants: `App\Livewire\Shopper\Products\VariantStock` (`app/Livewire/Shopper/Products/VariantStock.php:20-130`) requires `edit_product_variants`, same rules.
- **Allocation Engine:** `App\Actions\Warehouse\SuggestAllocation` (`app/Actions/Warehouse/SuggestAllocation.php:22-257`) filters eligible inventories by configured shipping origin driver (`eligibleInventories()`), ranks default warehouse first then highest stock then lowest id, prefers single warehouse that can fulfill full line qty, else splits across warehouses; falls back to default warehouse for `allow_backorder`, virtual, or untracked items; throws `InsufficientStockException` otherwise.
- **Allocation Override:** `App\Actions\Warehouse\OverrideAllocation` (`app/Actions/Warehouse/OverrideAllocation.php:32-784`), UI `OrderAllocationOverride` (`app/Livewire/Shopper/OrderAllocationOverride.php:33-243`), HTTP `POST /cpanel/orders/{order}/fulfillment/override-allocation` (`OverrideAllocationController.php:16-46`), audit log page `/cpanel/orders/allocation-logs` (`AllocationOverrideLogs.php:23-85`).
  - Refuses closed/cancelled orders, stock-released orders, reshipped parcels, shipments not `pending`/`ready`, shipments with AWB/tracking or provider `external_reference`, or insufficient destination stock.
  - Restores source stock (`allocation_override_restore`), debits destination stock (`allocation_override_debit`), moves shipment lines, deletes empty shipments, re-quotes rates, adjusts `price_amount` (or records `allocation_shipping_variance` in metadata if financially frozen/paid), and inserts `allocation_override_logs`.

## 4. Promotions & Discounts

- **Model & Status:** `Shopper\Core\Models\Discount` (`vendor/shopper/core/src/Models/Discount.php:42-125`). Types: `Percentage`, `FixedAmount`. Apply to: `Order`, `Products`. Min requirement: `None`, `Price`, `Quantity`. Eligibility: `Everyone`, `Customers`. Limits: `usage_limit` (`total_use >= usage_limit`), `usage_limit_per_user` (bool: 1x per user/email via `DiscountRedemption` + orders check).
- **Application:** Web `CartCouponController::store` (`app/Http/Controllers/Shop/CartCouponController.php:22-76`) & API `CartController::applyCoupon` (`app/Http/Controllers/Api/V1/CartController.php:176-226`) check active status, `hasReachedLimit()`, `DiscountRedemption::hasActiveRedemption($discount->id, $userEmail)`, then `CartManager::applyCoupon` -> `DiscountValidator` (`vendor/shopper/cart/src/Discounts/DiscountValidator.php:17-96`) & `DiscountCalculator` (`DiscountCalculator.php:24-167`). Rejects if resulting `discountTotal <= 0`.
- **Checkout & Cancel:** `CreateOrder::sanitizeCouponBeforeOrder` (`app/Actions/CreateOrder.php:660-699`) re-validates before order creation and records `DiscountRedemption`. `ReleaseDiscountOnOrderCancelled` returns coupon usage on unpaid cancel.
- **Audit hotspot:** Check `DiscountForm` in cpanel (IDR fixed amount scaling/patch), percentage > 100, case-insensitive code matching, scheduled/expired/exhausted/ineligible/below-min error messages, and per-user limit enforcement on guest -> login checkout.

## 5. Store Settings & Provider Switching

- **General Settings:** `App\Livewire\Shopper\Pages\Settings\General` (`app/Livewire/Shopper/Pages/Settings/General.php:16-104`) adds PKP/PPN 11% & `invoice_prefix`.
  - **Audit hotspot:** `General::store()` saves `$baseState`, writes cleaned PKP/invoice keys, then calls `parent::store()` which calls `$this->saveSettings($this->form->getState())` — overwriting the cleaned PKP/invoice keys with raw form values!
- **Active Provider Switch:** `App\Support\ActiveProvider` (`app/Support/ActiveProvider.php:46-209`) reads DB `active_{payment,shipping}_provider` -> config `shopper.{payment,shipping}.provider` -> first configured family. `php artisan providers:status` prints status.
  - Managed via `Carriers::switchProviderAction()` (`app/Livewire/Shopper/Pages/Settings/Carriers.php:39-80`) and `PaymentMethods::switchProviderAction()` (`app/Livewire/Shopper/Pages/Settings/PaymentMethods.php:38-79`).
  - Switching to `none` disables provider quotes/methods and falls back to Shopper zone shipping options + manual payment methods (`FetchDeliveryRates.php:75-96`, `FetchPaymentMethods.php:20-38`).
- **Zones, Carriers & Shipping Options:** `FetchDeliveryRates` filters provider couriers by `carriers.is_enabled` AND zone membership (`$zone->carriers()`); manual options come from `$zone->shippingOptions()->where('is_enabled', true)`.
- **Payment Methods:** `FetchPaymentMethods` returns `$zone->paymentMethods()->where('is_enabled', true)` filtered by `PaymentMethodCatalog::available()`. Footer mirrors enabled methods/carriers via `HandleInertiaRequests.php:98-185`.
- **Taxes:** `TaxZone` (`is_tax_inclusive`) + `TaxRate` (`PPN 11%`). Storefront tax label comes from `current_tax_label()` (`app/helpers.php:41-61`).
  - **Audit hotspot:** `resources/js/pages/shop/cart.vue:36-40` computes `totalAmount = subtotal - discountTotal` without adding `taxTotal` when `is_tax_inclusive = false`! Check how checkout and cart behave when toggling tax-inclusive vs tax-exclusive.
- **Legal Pages:** Two separate systems!
  1. Shopper cpanel `/cpanel/setting/legal` saves to `sh_legals` table (`Legal` model).
  2. Public routes `/legal/syarat-ketentuan`, `/legal/kebijakan-privasi`, `/bantuan`, `/hapus-akun` (`LegalPageController.php:18-66`) read from `mobile/lib/legal-content.json` via `App\Support\LegalContent`, NOT `sh_legals`! Record as open question / verify whether `sh_legals` edits appear anywhere on storefront.

## 6. Customers, Review Moderation & Reports, Dashboard Figures

- **Customers:** `/cpanel/customers`, `/cpanel/customers/create`, `/cpanel/customers/{user}/show` (profile, addresses, orders, anonymize action -> `User::booted()` revokes Sanctum tokens & DB sessions).
- **Reviews & Reports:**
  - Customer submits review via web `POST /shop/{slug}/reviews` (`ProductReviewController::store`) or API `POST /api/v1/catalog/products/{slug}/reviews` (only verified purchasers of delivered/completed order; created with `approved = false`).
  - Reporting a review (`POST /shop/reviews/{review}/report` or `POST /api/v1/catalog/reviews/{review}/report`) inserts into `review_reports` (unique per user+review) and automatically sets `approved = false`.
  - Admin moderates at `/cpanel/reviews` via `App\Livewire\Shopper\SlideOvers\ReviewDetail` (`ReviewDetail.php:13-63`): shows reporter list, allows toggling `approved` (`edit_reviews`), dismissing reports (`dismissReports()`), or deleting (`delete_reviews`).
- **Dashboard Figures (`App\Livewire\Shopper\Pages\Dashboard`):**
  - `OperationalAlerts`: counts pending `OrderPaymentProof`, open `PaymentDispute`, requested `OrderReturnRequest`, overdue paid unshipped orders (`>24h`), and provider quotas.
  - `StatCards` (`finance-dashboard` gate): calls `FinanceReportService::profitAndMargin($from, $to)` for `7d|30d|mtd|ytd`, computes orders, net revenue, gross profit, margin %, AOV.
  - `RevenueChart` (`finance-dashboard` gate): 14-day daily revenue & profit buckets in `Asia/Jakarta`.
  - `TopSellingProducts` (`finance-dashboard` gate): top 6 products by `SUM(unit_price_amount * quantity)` across non-cancelled paid orders.
  - `RecentOrders`: latest 8 orders.

## 7. CSA Integration Screen (Unconfigured / Inert)

- Registered by `App\Integrations\Csa\CsaAddon` (`CsaAddon.php:24-79`) at `/cpanel/integrations/csa` (`CsaIntegrationPage`).
- With no `CSA_BASE_URL` / `CSA_SECRET_KEY` in `.env`: `Csa::configured()` and `Csa::enabled()` are `false`.
- Order Detail hook (`CsaAddon::rendersCardFor`) returns `false` when unconfigured and no sync records exist, so no CSA card leaks onto orders.
- Listeners (`QueueCsaSyncOnOrderPaid`, `QueueCsaSyncOnOrderCompleted`, `QueueCsaCancelOnOrderCancelled`) must stay no-op; `php artisan csa:status` & `csa:sync-pending` must exit cleanly without network calls; `/cpanel/integrations/csa` must render cleanly, show unconfigured state, allow config save by authorized staff without breaking, and refuse `syncPendingNow` gracefully with warning notification.
