# Lane L7 Inventory — Production Parity & Operations

Scope: prove OceanMall on its documented production stack (PostgreSQL 17, Redis for session/cache/queue, Laravel Octane with FrankenPHP), verify production boot/caches/seeding/schedules/queue restart, audit query/index readiness under concurrent smoke traffic, and confirm operations gaps.

## 1. Runtime stack and config

- Database config: [config/database.php](config/database.php#L109-L128) (`pgsql` connection sets `timezone` to `DB_TIMEZONE`/`APP_TIMEZONE` default `Asia/Jakarta`).
- Redis config: [config/database.php](config/database.php#L174-L210) (`predis`, `default` and `cache` connections, `REDIS_PREFIX`).
- Octane config: [config/octane.php](config/octane.php#L41-L236) (`server` env `OCTANE_SERVER` defaults to `roadrunner`, README specifies `frankenphp` on port `8087`; `listeners` use `Octane::prepareApplicationForNextOperation()` + `prepareApplicationForNextRequest()` + `FlushOnce` + `FlushTemporaryContainerInstances`; `flush` array at line 137 is currently empty `[]`).
- Start script: [package.json](package.json#L6) (`npm run start` runs `php artisan octane:start --server=frankenphp --host=127.0.0.1 --port=8087`).
- FrankenPHP binary / worker: `public/frankenphp-worker.php` is absent on fresh checkout (copied on first start by [StartFrankenPhpCommand.php](vendor/laravel/octane/src/Commands/StartFrankenPhpCommand.php#L62) via `InstallsFrankenPhpDependencies`); `frankenphp` and `frankenphp-worker.php` are gitignored in [.gitignore](.gitignore).
- Logging config: [config/logging.php](config/logging.php#L21-L130) (default `stack` -> `single` file `storage/logs/laravel.log`, no Sentry/Bugsnag/Flare/Nightwatch package installed).
- Production defaults: [AppServiceProvider.php](app/Providers/AppServiceProvider.php#L277-L299) (`CarbonImmutable`, `DB::prohibitDestructiveCommands(app()->isProduction())`, `ResetPassword` URL from `APP_URL`, 12+ char uncompromised password rule in production).

## 2. PostgreSQL test suite and CI (Part A)

- CI workflow: [.github/workflows/ci.yml](.github/workflows/ci.yml#L16-L83) runs PHPUnit on SQLite only (`pdo_sqlite`), with no PostgreSQL service job.
- PHPUnit config: [phpunit.xml](phpunit.xml#L28-L30) uses `<env>` (not `force="true"`), so process env `DB_*` overrides SQLite.
- Baseline PG 17 run ([phpunit-postgresql.txt](../../evidence/baseline/phpunit-postgresql.txt)): 1438 tests, 1423 passed, 4 failed, 10 errors, 1 skipped.
  - 9 errors (`operator does not exist: text ->> unknown` on `notifications.data`): [OrderPaidFlowTest.php](tests/Feature/Orders/OrderPaidFlowTest.php#L119) (lines 119, 176) and [CpanelCancelReleaseStockTest.php](tests/Feature/QaRegression/CpanelCancelReleaseStockTest.php#L387) (7 tests via `cancelledNotifications()`).
  - 1 error (`value too long for type character varying(32)` on `sh_orders.number`): [KomerceDriverStandardComplianceTest.php](tests/Unit/Komerce/Payment/KomerceDriverStandardComplianceTest.php#L69).
  - 3 failures (`assertSame` on `jsonb` arrays where PostgreSQL reorders object keys by key length then lex order): [ProviderNeutralAddressApiTest.php](tests/Feature/Shipping/ProviderNeutralAddressApiTest.php#L85), [ProviderNeutralDataMigrationTest.php](tests/Feature/Shipping/ProviderNeutralDataMigrationTest.php#L156), [XenditModuleTest.php](tests/Feature/Xendit/XenditModuleTest.php#L131).
  - 1 failure (`production_database_and_backup` gate returns `PARTIAL` on PG instead of `FAIL` on SQLite): [KomerceUatCommandTest.php](tests/Feature/Komerce/KomerceUatCommandTest.php#L44).

## 3. Octane state-leak surface (Part B)

Suspects mapped from container bindings, static properties, runtime `config()->set`, and Shopper vendor singletons:

- App singletons:
  - `CheckoutAllocationContext` ([AppServiceProvider.php](app/Providers/AppServiceProvider.php#L88)) — **singleton** holding mutable `?AllocationPlan $plan`. Cleared in `finally` at [CreateOrder.php](app/Actions/CreateOrder.php#L114-L121), but any path skipping `clear()` or direct resolution retains state across requests; should be `scoped`.
  - `CsaSettings` ([CsaServiceProvider.php](app/Integrations/Csa/CsaServiceProvider.php#L35), [CsaSettings.php](app/Integrations/Csa/Support/CsaSettings.php#L30)) — **singleton** holding `private ?array $memo = null`. Never cleared between Octane requests; settings saved on Worker #1 or CLI leave `$memo` stale on other workers indefinitely. Should be `scoped`.
  - `ProviderQuotaRegistry`, `CarrierLogos`, `PaymentLogos` ([AppServiceProvider.php](app/Providers/AppServiceProvider.php#L90), lines 425-426) — boot-registered closure registries (stateless closures, inspect for duplicate registration).
- App scoped bindings (flushed by `FlushTemporaryContainerInstances` -> `forgetScopedInstances()`):
  - `ShippingQuoteContext` ([AppServiceProvider.php](app/Providers/AppServiceProvider.php#L89)).
  - `KomerceCapabilities`, `KomerceTrackingContext`, `KomercePaymentLookupContext` ([KomerceServiceProvider.php](app/Integrations/Komerce/KomerceServiceProvider.php#L67-L69)).
- Static properties in `app/`:
  - `PaymentReturnUrl::$urls` ([PaymentReturnUrl.php](app/Payment/PaymentReturnUrl.php#L17)) — static array keyed by order id/object id; documented as "request-scoped" but never flushed by Octane.
  - `OrderCustomer::$shippingAddressShownElsewhere` ([OrderCustomer.php](app/Livewire/Shopper/OrderCustomer.php#L21)) — keyed by addon id (bounded).
  - `MirrorManualShopperShipping::$suspended` and `$scopedTargetShipmentId` ([MirrorManualShopperShipping.php](app/Actions/Shipping/MirrorManualShopperShipping.php#L40-L42)) — guarded by `try/finally`.
  - `InventoryObserver::$pending` ([InventoryObserver.php](app/Observers/InventoryObserver.php#L35)) — `WeakMap`.
- Runtime `config()->set(...)`:
  - [AppServiceProvider.php](app/Providers/AppServiceProvider.php#L103-L144) sets Shopper component class mappings inside `$this->app->booting(...)` (runs once at worker boot before request sandbox cloning).
- Shopper vendor singletons:
  - `SidebarManager` ([SidebarServiceProvider.php](vendor/shopper/sidebar/src/SidebarServiceProvider.php#L64), [SidebarManager.php](vendor/shopper/sidebar/src/SidebarManager.php#L34-L40), [ContainerResolver.php](vendor/shopper/sidebar/src/Infrastructure/ContainerResolver.php#L15-L26)) — **CRITICAL SUSPECT**: `SidebarManager` binds `AdminSidebar::class` as a container `singleton` on first `/cpanel` request; on subsequent requests on the same Octane worker, `ContainerResolver` resolves the same `AdminSidebar` instance and calls `$sidebar->build()` again onto the same `Menu` object, potentially leaking/duplicating sidebar items across staff roles!
  - `CartSessionManager` ([CartServiceProvider.php](vendor/shopper/cart/src/CartServiceProvider.php#L47), [CartSessionManager.php](vendor/shopper/cart/src/CartSessionManager.php#L13-L15)) — singleton holding `SessionManager`; must verify isolation across two customers on `--workers=1`.
  - `PaymentManager` & `ShippingManager` ([PaymentManager.php](vendor/shopper/payment/src/PaymentManager.php#L16), [ShippingManager.php](vendor/shopper/shipping/src/ShippingManager.php#L19)) — singletons caching driver instances; check whether cached drivers hold stale config or scoped dependencies.
  - `ShopperPanel` (`'shopper'` is `scoped`, [ShopperServiceProvider.php](vendor/shopper/framework/src/ShopperServiceProvider.php#L112)) — verify addons (`OceanMallStoreAddon`, `KomerceAddon`, `CsaAddon`) keep working on request #2+.
  - `ActiveProvider` ([ActiveProvider.php](app/Support/ActiveProvider.php#L103-L116)) — reads `shopper_setting("active_{$section}_provider", false)` which still uses 1-second Redis cache ([helpers.php](vendor/shopper/core/src/helpers.php#L46-L50)); verify behavior when toggled.

## 4. Production boot, caches, seeds, schedules, queue (Part C)

- `env()` outside `config/` (returns `null` after `config:cache`):
  - [KomerceUat.php](app/Integrations/Komerce/Console/KomerceUat.php#L235): `env('BACKUP_DISK')`, `env('DB_BACKUP_PATH')`.
  - [KomerceUat.php](app/Integrations/Komerce/Console/KomerceUat.php#L419): `env('SENTRY_LARAVEL_DSN')`.
  - [KomerceUat.php](app/Integrations/Komerce/Console/KomerceUat.php#L421): `env('NIGHTWATCH_ENABLED')`.
- Production seeding: [DatabaseSeeder.php](database/seeders/DatabaseSeeder.php#L47-L60) and [StoreConfigSeeder.php](database/seeders/StoreConfigSeeder.php#L21-L76) read `config('app.admin.email')` and `config('app.admin.password')` from [config/app.php](config/app.php#L138-L143). Demo seeders use `DemoDataOnly`.
- Scheduled commands (`php artisan schedule:list` vs [README.md](README.md#L368-L382)):
  - [routes/console.php](routes/console.php#L35-L67): `shipping:fulfill-paid` (5m), `shipping:refresh-tracking` (hourly), `shipping:sync-carriers` (00:15), `orders:expire-unpaid` (15m), `shopper:prune-carts` (02:30, missing from README table).
  - [KomerceServiceProvider.php](app/Integrations/Komerce/KomerceServiceProvider.php#L160): `komerce:capabilities` (00:05).
  - [CsaServiceProvider.php](app/Integrations/Csa/CsaServiceProvider.php#L58): `csa:sync-pending` (15m, missing from README table).
- Deploy documentation gaps ([README.md](README.md#L30-L94)): missing `php artisan storage:link` (D-009), `config:cache` (README actually says `config:clear` instead of `config:cache`!), `view:cache`, `event:cache`, `php artisan migrate --force`, FrankenPHP binary / `public/frankenphp-worker.php` setup, supervisor/systemd setup for Octane, queue worker, and cron scheduler.

## 5. Concurrency smoke & PostgreSQL query/index audit (Part D)

- Endpoints to smoke under Octane + PG + Redis: `/` (home), category page, product PDP, `/search?q=minimo`, `/api/v1/cart` (guest + authenticated).
- Missing PostgreSQL index candidates spotted in schema inspection:
  - `sh_orders.number` — no index on `number` despite frequent lookups by order number (webhooks, CLI, payment sync, search).
  - `sh_orders.metadata` (`jsonb`) — unindexed JSON path queries in [MarkOrderPaidFromKomerce.php](app/Integrations/Komerce/Actions/Payment/MarkOrderPaidFromKomerce.php#L240-L242) and [KomercePaymentProvider.php](app/Integrations/Komerce/Support/KomercePaymentProvider.php#L105-L107) (`metadata->komerce_payment_ref`, `metadata->komerce->payment_ref`, `metadata->komerce->qrisly_history_id`).
  - `order_shipments.metadata` (`json`, not `jsonb`!) — unindexed JSON path queries in [ApplyDeliveryWebhookStatus.php](app/Integrations/Komerce/Actions/Shipping/ApplyDeliveryWebhookStatus.php#L86), [ApplyBiteshipWebhook.php](app/Integrations/Biteship/Actions/ApplyBiteshipWebhook.php#L90), [KiriminAjaWebhookController.php](app/Integrations/KiriminAja/Http/Controllers/KiriminAjaWebhookController.php#L138), [KomerceShipments.php](app/Integrations/Komerce/Support/KomerceShipments.php#L90). Also no index on `order_shipments.awb` or `tracking_number`.
  - `sh_carts.metadata` (`jsonb`) — unindexed `metadata->guest_token` lookup in [CustomerCart.php](app/Support/CustomerCart.php#L123).
  - `sh_products` — no composite index on `(is_visible, published_at)` for storefront catalog/home/category/search queries.

## 6. Operations gaps (Part E)

- Error monitoring: no Sentry / Bugsnag / Flare / Nightwatch / Horizon / Pulse installed in [composer.json](composer.json); logs default to local `storage/logs/laravel.log` ([config/logging.php](config/logging.php#L55-L66)).
- Database backups: no backup package (`spatie/laravel-backup`), no scheduled backup command in [routes/console.php](routes/console.php), no backup script or runbook.
- Failed AWB booking visibility: [FulfillOrderShipment.php](app/Jobs/FulfillOrderShipment.php) retries 5x and writes errors into `order_shipments.metadata.fulfillment_error` (and `komerce.fulfillment_error`). [OperationalAlerts.php](app/Livewire/Shopper/Dashboard/OperationalAlerts.php) only counts paid orders unshipped > 24h; failed AWB bookings and `failed_jobs` are not alerted on the dashboard or sent to any alert channel.
