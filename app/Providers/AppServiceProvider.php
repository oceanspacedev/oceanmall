<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\GetCountriesByZone;
use App\Actions\Notify\NotifyOrderCustomer;
use App\Actions\Shipping\MirrorManualShopperShipping;
use App\Addons\Store\OceanMallStoreAddon;
use App\Auth\ActiveAccountUserProvider;
use App\Enums\OrderNotificationType;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Middleware\AuthenticateShopperIdentity;
use App\Http\Middleware\DispatchShopperForStaffOnly;
use App\Http\Middleware\EnsureStaffHasTwoFactor;
use App\Http\Middleware\ShopperDashboardAfterTwoFactorSetup;
use App\Http\Middleware\StartSession;
use App\Http\Responses\CpanelStaffLoginResponse;
use App\Listeners\CancelShipmentsOnOrderCancelled;
use App\Listeners\FulfillShipmentsOnOrderPaid;
use App\Listeners\RecordOrderPaidFinancials;
use App\Listeners\ReleaseDiscountOnOrderCancelled;
use App\Listeners\SendOrderPaidNotification;
use App\Livewire\Shopper\Forms\ExampleTextInput;
use App\Livewire\Shopper\Forms\MoneyInput;
use App\Livewire\Shopper\Pages\AbandonedCarts;
use App\Livewire\Shopper\Pages\CollectionEdit;
use App\Livewire\Shopper\Pages\CollectionIndex;
use App\Livewire\Shopper\Pages\CustomerCreate;
use App\Livewire\Shopper\Pages\CustomerIndex as ShopperCustomerIndexPage;
use App\Livewire\Shopper\Pages\CustomerShow as ShopperCustomerShowPage;
use App\Livewire\Shopper\Pages\Dashboard as ShopperDashboardPage;
use App\Livewire\Shopper\Pages\DiscountIndex as ShopperDiscountIndexPage;
use App\Livewire\Shopper\Pages\OrderDetail;
use App\Livewire\Shopper\Pages\OrderIndex as ShopperOrderIndexPage;
use App\Livewire\Shopper\Pages\OrderShipments;
use App\Livewire\Shopper\Pages\ProductIndex;
use App\Livewire\Shopper\Pages\ReviewIndex;
use App\Livewire\Shopper\Pages\Settings\Carriers as ShopperCarriersPage;
use App\Livewire\Shopper\Pages\Settings\General as ShopperGeneralSettingsPage;
use App\Livewire\Shopper\Pages\Settings\Locations as ShopperLocationsPage;
use App\Livewire\Shopper\Pages\Settings\PaymentMethods as ShopperPaymentMethodsPage;
use App\Livewire\Shopper\Pages\Settings\Taxes;
use App\Livewire\Shopper\Pages\Settings\TeamIndex as ShopperTeamIndexPage;
use App\Livewire\Shopper\Pages\Settings\TeamRoles as ShopperTeamRolesPage;
use App\Livewire\Shopper\RefusePanelLoginEarly;
use App\Livewire\Shopper\SlideOvers\ReviewDetail;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Channel;
use App\Models\Collection;
use App\Models\OrderNote;
use App\Models\OrderPaymentProof;
use App\Models\OrderReturnRequest;
use App\Models\OrderShipment;
use App\Models\PaymentDispute;
use App\Models\Price;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Observers\InventoryObserver;
use App\Observers\OrderShipmentObserver;
use App\Observers\ShopperOrderShippingObserver;
use App\Payment\Drivers\ConfirmFirstStripeDriver;
use App\Shipping\ShippingQuoteContext;
use App\Stock\AllocationPlanStockAllocator;
use App\Stock\BundleContents;
use App\Support\CarrierLogos;
use App\Support\CartLock;
use App\Support\CartOwner;
use App\Support\CatalogCache;
use App\Support\CheckoutAllocationContext;
use App\Support\CustomerCart;
use App\Support\LegalContent;
use App\Support\PaymentLogos;
use App\Support\ProviderAnswers;
use App\Support\ProviderQuotaRegistry;
use App\Support\RateLimitClient;
use App\Support\RequestSidebarManager;
use App\Support\RequestText;
use App\Support\StorageDisk;
use App\Support\StoreSettings;
use Aws\CommandInterface;
use Aws\Middleware as AwsMiddleware;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\TextInput;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession as LaravelStartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Pluralizer;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Shopper\Cart\Models\Cart;
use Shopper\Components\Form\MoneyInput as ShopperMoneyInput;
use Shopper\Contracts\LoginResponse as ShopperLoginResponse;
use Shopper\Core\Contracts\StockAllocator;
use Shopper\Core\Events\Orders\OrderCancelled;
use Shopper\Core\Events\Orders\OrderPaid;
use Shopper\Core\Events\Orders\OrderShipmentCreated;
use Shopper\Core\Events\Orders\OrderShipmentDelivered;
use Shopper\Core\Events\Orders\OrderShipped;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\OrderRefund;
use Shopper\Core\Models\OrderShipping;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price as ShopperPrice;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\TaxZone;
use Shopper\Core\Models\Zone;
use Shopper\Http\Middleware\Authenticate as ShopperAuthenticate;
use Shopper\Http\Middleware\Dashboard as ShopperDashboardMiddleware;
use Shopper\Http\Middleware\DispatchShopper;
use Shopper\Payment\Facades\Payment;
use Shopper\ShopperPanel;
use Shopper\Sidebar\SidebarManager;
use Shopper\Stripe\StripeDriver;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CheckoutAllocationContext::class);
        $this->app->scoped(ShippingQuoteContext::class);
        $this->app->scoped(StoreSettings::class);
        $this->app->scoped(CatalogCache::class);
        $this->app->scoped(LegalContent::class);
        $this->app->scoped(ProviderAnswers::class);
        $this->app->scoped(GetCountriesByZone::class);
        $this->app->singleton(ProviderQuotaRegistry::class);
        $this->app->bind(StockAllocator::class, AllocationPlanStockAllocator::class);
        $this->app->bind(DispatchShopper::class, DispatchShopperForStaffOnly::class);
        $this->app->bind(ShopperAuthenticate::class, AuthenticateShopperIdentity::class);
        $this->app->bind(ShopperDashboardMiddleware::class, ShopperDashboardAfterTwoFactorSetup::class);
        $this->app->singleton(SidebarManager::class, RequestSidebarManager::class);
        // Every route that starts a session (the web group, Shopper's /cpanel
        // routes, Livewire) refuses a session id the store does not hold.
        $this->app->singleton(LaravelStartSession::class, static fn (Application $app): StartSession => new StartSession(
            $app->make(SessionManager::class),
            static fn (): CacheFactory => $app->make(CacheFactory::class),
        ));

        $this->registerShopperAddons();

        // Filament builds fields through the container: every price field of the
        // panel reads and masks rupiah without decimals (App\Livewire\Shopper\Forms\MoneyInput).
        $this->app->bind(ShopperMoneyInput::class, MoneyInput::class);
        $this->app->bind(TextInput::class, ExampleTextInput::class);

        // Order *pages* are routed straight from config('shopper.components.order.pages.*')
        // and Shopper loads its routes before addons boot, so these overrides cannot live
        // in an addon. They name no provider: each action decides per order from the
        // order's own payment / shipping drivers and otherwise returns Shopper's own
        // action, so they are safe in every mode. Set single keys instead of publishing
        // config/shopper/components/order.php: Shopper merges that file shallowly, so a
        // published copy would hide components added by future Shopper releases.
        $this->app->booting(function (): void {
            config()->set(
                'shopper.components.order.pages.order-shipments',
                OrderShipments::class,
            );
            config()->set(
                'shopper.components.order.pages.order-detail',
                OrderDetail::class,
            );
            config()->set(
                'shopper.components.review.components.slide-overs.review-detail',
                ReviewDetail::class,
            );
            config()->set(
                'shopper.components.setting.pages.team-index',
                ShopperTeamIndexPage::class,
            );
            config()->set(
                'shopper.components.setting.pages.team-roles',
                ShopperTeamRolesPage::class,
            );
            config()->set(
                'shopper.components.setting.pages.payment-methods',
                ShopperPaymentMethodsPage::class,
            );
            config()->set(
                'shopper.components.setting.pages.carriers',
                ShopperCarriersPage::class,
            );
            config()->set(
                'shopper.components.setting.pages.location-index',
                ShopperLocationsPage::class,
            );
            config()->set(
                'shopper.components.setting.pages.general',
                ShopperGeneralSettingsPage::class,
            );
            config()->set(
                'shopper.components.order.pages.order-index',
                ShopperOrderIndexPage::class,
            );
            config()->set(
                'shopper.components.dashboard.pages.dashboard',
                ShopperDashboardPage::class,
            );
            config()->set(
                'shopper.components.discount.pages.discount-index',
                ShopperDiscountIndexPage::class,
            );
            config()->set(
                'shopper.components.customer.pages.customer-index',
                ShopperCustomerIndexPage::class,
            );
            config()->set(
                'shopper.components.customer.pages.customer-create',
                CustomerCreate::class,
            );
            config()->set(
                'shopper.components.customer.pages.customer-show',
                ShopperCustomerShowPage::class,
            );
            config()->set(
                'shopper.components.order.pages.order-abandoned-carts',
                AbandonedCarts::class,
            );
            config()->set(
                'shopper.components.product.pages.product-index',
                ProductIndex::class,
            );
            config()->set(
                'shopper.components.review.pages.review-index',
                ReviewIndex::class,
            );
            config()->set(
                'shopper.components.collection.pages.collection-index',
                CollectionIndex::class,
            );
            config()->set(
                'shopper.components.collection.pages.collection-edit',
                CollectionEdit::class,
            );
            config()->set(
                'shopper.components.setting.pages.taxes',
                Taxes::class,
            );
            // Shopper registers /cpanel/setting/analytics without a page: the address answered 500.
            config()->set(
                'shopper.components.setting.pages.analytics',
                config('shopper.components.setting.pages.setting-index'),
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        OrderShipment::observe(OrderShipmentObserver::class);
        Inventory::observe(InventoryObserver::class);
        OrderShipping::observe(ShopperOrderShippingObserver::class);

        // The bundle a component's stock row moved for (StockMovements; StockHistory names it).
        InventoryHistory::resolveRelationUsing('bundle', static fn (InventoryHistory $row): MorphTo => $row->morphTo('bundle', 'bundle_type', 'bundle_id'));

        // The code of the order's storefront links (account/orders/{order:public_id}).
        Order::creating(static function (Order $order): void {
            if (blank($order->public_id)) {
                $order->public_id = (string) Str::uuid();
            }
        });

        // What a bundle line was made of when it was sold: the order's recipe and the names it shows.
        OrderItem::creating(BundleContents::stamp(...));

        Order::resolveRelationUsing('refunds', static fn (Order $order) => $order->hasMany(OrderRefund::class, 'order_id'));
        Order::resolveRelationUsing('returnRequests', static fn (Order $order) => $order->hasMany(OrderReturnRequest::class, 'order_id'));
        Order::resolveRelationUsing('paymentProofs', static fn (Order $order) => $order->hasMany(OrderPaymentProof::class, 'order_id'));
        Order::resolveRelationUsing('orderNotes', static fn (Order $order) => $order->hasMany(OrderNote::class, 'order_id'));
        Order::resolveRelationUsing('paymentDisputes', static fn (Order $order) => $order->hasMany(PaymentDispute::class, 'order_id'));

        $this->configureDefaults();
        $this->configureStorage();
        $this->configureCacheInvalidation();
        $this->configureRateLimits();
        $this->configureAuthorization();
        $this->configureShopperLogos();
        $this->configureShopperStaffLogin();
        $this->configureOrderEvents();
        $this->configurePaymentDrivers();
        $this->configureErrorReports();

        if (class_exists(Livewire::class)) {
            Livewire::addPersistentMiddleware([
                ShopperDashboardMiddleware::class,
                EnsureStaffHasTwoFactor::class,
            ]);
        }
    }

    /**
     * Shopper's Stripe driver with the store's confirm-first checkout
     * contract (AppPaymentContractsConfirmsBeforeOrder). App providers boot
     * after package providers, so this replaces the shopper/stripe creator.
     */
    /** A provider's refusal quotes the buyer: ErrorReport cuts what was answered. */
    protected function configureErrorReports(): void
    {
        if (config('sentry.dsn')) {
            Event::listen(static function (ResponseReceived $event): void {
                app(ProviderAnswers::class)->remember($event->response);
            });
        }
    }

    protected function configurePaymentDrivers(): void
    {
        if (! class_exists(StripeDriver::class)) {
            return;
        }

        Payment::extend('stripe', static function (): ConfirmFirstStripeDriver {
            $secret = (string) (config('shopper.stripe.secret_key') ?: config('shopper.payment.drivers.stripe.credentials.secret_key'));
            $publishable = (string) (config('shopper.stripe.publishable_key') ?: config('shopper.payment.drivers.stripe.credentials.publishable_key'));

            return new ConfirmFirstStripeDriver(
                new StripeDriver(
                    secretKey: $secret,
                    publishableKey: $publishable,
                    webhookSecret: (string) (config('shopper.stripe.webhook_secret') ?: config('shopper.payment.drivers.stripe.credentials.webhook_secret')),
                    captureMethod: (string) config('shopper.stripe.capture_method', 'manual'),
                ),
                $secret,
                $publishable,
            );
        });
    }

    /**
     * Shopper order events drive the post-payment flow for every payment and
     * shipping driver (and Shopper's own cpanel "mark paid").
     */
    protected function configureOrderEvents(): void
    {
        // Turning two-step verification on signs out mobile tokens issued before
        // it (possibly to someone else who knew the password). When confirmed
        // from the mobile app itself (which just proved password + TOTP code),
        // that device's current token stays and every other token is revoked.
        Event::listen(TwoFactorAuthenticationConfirmed::class, static function (TwoFactorAuthenticationConfirmed $event): void {
            $current = $event->user->currentAccessToken();
            $currentKey = $current instanceof PersonalAccessToken ? $current->getKey() : null;

            $event->user->tokens()
                ->when(is_int($currentKey) || is_string($currentKey), static fn ($query) => $query->whereKeyNot($currentKey))
                ->delete();
        });

        Event::listen(OrderPaid::class, RecordOrderPaidFinancials::class);
        Event::listen(OrderPaid::class, SendOrderPaidNotification::class);
        Event::listen(OrderPaid::class, FulfillShipmentsOnOrderPaid::class);
        Event::listen(OrderShipmentCreated::class, static function (OrderShipmentCreated $event): void {
            resolve(MirrorManualShopperShipping::class)->handle($event->shipment);
        });
        Event::listen(OrderShipped::class, static function (OrderShipped $event): void {
            resolve(NotifyOrderCustomer::class)->handle(
                $event->order,
                OrderNotificationType::Shipped,
            );
        });
        Event::listen(OrderShipmentDelivered::class, static function (OrderShipmentDelivered $event): void {
            resolve(NotifyOrderCustomer::class)->handle(
                $event->order,
                OrderNotificationType::Delivered,
            );
        });
        Event::listen(OrderCancelled::class, CancelShipmentsOnOrderCancelled::class);
        Event::listen(OrderCancelled::class, ReleaseDiscountOnOrderCancelled::class);

        Event::listen(Login::class, static function (Login $event): void {
            if ($event->guard !== 'web' || ! $event->user instanceof User || ! request()->hasSession()) {
                return;
            }

            $customers = resolve(CustomerCart::class);
            $session = request()->session();
            // The browser session the login came with, if the store held it
            // as the request began (the session has a new id here: SessionGuard
            // gives it one before Login, and destroys this one). The
            // browser's other tabs still send it, and a first add in one of
            // them created and holds its cart under its key. A session the
            // store did not hold (expired, evicted) names nothing: its key
            // is not looked up (App\Http\Middleware\StartSession gave it a new id).
            $sessionKey = CartOwner::loadedSessionKey();

            // The customer, then that browser session (CartLock), then the
            // session's cart. The destroy above happens before this holds the
            // key, and a guest add checks the session once it holds the key
            // (CartOwner::hold()): an add that found it live commits before
            // this looks, and is adopted; one that holds the key after this
            // finds it ended and writes nothing.
            $unpriced = DB::transaction(static function () use ($customers, $session, $sessionKey, $event): array {
                CartLock::holdCustomer($event->user);

                if ($sessionKey !== null) {
                    CartLock::holdBrowserSession($sessionKey);
                }

                $cartId = $session->get((string) config('shopper.cart.session.key', 'shopper_cart'));
                $held = is_numeric($cartId) ? Cart::query()->whereNull('completed_at')->find((int) $cartId) : null;

                return $customers->mergeSessionCart($event->user, $held ?? ($sessionKey !== null ? $customers->findForSession($sessionKey) : null));
            });

            // Guest lines the account's cart cannot price stay on the guest cart.
            if ($unpriced !== []) {
                Inertia::flash('toast', ['type' => 'info', 'message' => CustomerCart::unpricedNotice($unpriced, (string) $customers->open($event->user)?->currency_code)]);
            }
        });
    }

    /**
     * Register the generic store addon on every scoped Shopper instance
     * (Octane-safe). Shopper boots addons immediately after resolving the
     * panel, so this must run via afterResolving rather than boot().
     * Provider modules register their own addon the same way.
     */
    protected function registerShopperAddons(): void
    {
        $this->app->afterResolving('shopper', static function (ShopperPanel $panel): void {
            $addon = new OceanMallStoreAddon;

            if (! $panel->hasAddon($addon->getId())) {
                $panel->addon($addon);
            }
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        // config/auth.php: a suspended or anonymized account signs in nowhere.
        Auth::provider('active-eloquent', static fn (Application $app, array $config): ActiveAccountUserProvider => new ActiveAccountUserProvider($app['hash'], $config['model']));
        // Sanctum loads a token's owner itself, past the provider: a token
        // issued while the account was being revoked must not work either.
        Sanctum::authenticateAccessTokensUsing(static fn (PersonalAccessToken $token, bool $isValid): bool => $isValid
            && ! ($token->tokenable instanceof User && $token->tokenable->accessRevoked()));

        // Customer reset links always point at APP_URL, never at the request Host.
        ResetPassword::createUrlUsing(static fn (object $notifiable, string $token): string => rtrim((string) config('app.url'), '/')
            .route('password.reset', ['token' => $token, 'email' => $notifiable->getEmailForPasswordReset()], false));

        Password::defaults(
            fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );

        // Shopper's team page pluralises the translated word with English rules
        // ("0 akuns"); Indonesian nouns do not take a plural ending.
        if (! in_array('akun', Pluralizer::$uncountable, true)) {
            Pluralizer::$uncountable[] = 'akun';
        }
    }

    /**
     * Configure stateless S3 / S3-compatible (Cloudflare R2, MinIO, Spaces)
     * storage support across Laravel Storage, Spatie MediaLibrary, Livewire
     * direct S3 uploads, and Shopper/Filament cPanel forms.
     */
    protected function configureStorage(): void
    {
        Storage::extend('s3', static function (Application $app, array $config): AwsS3V3Adapter {
            /** @var FilesystemManager $manager */
            $manager = $app->make('filesystem');

            /** @var AwsS3V3Adapter $adapter */
            $adapter = $manager->createS3Driver($config);

            if (($config['disable_acl'] ?? false) === true) {
                $adapter->getClient()->getHandlerList()->prependInit(
                    AwsMiddleware::mapCommand(static function (CommandInterface $command): CommandInterface {
                        if (isset($command['ACL'])) {
                            unset($command['ACL']);
                        }

                        return $command;
                    }),
                    'oceanmall_strip_s3_acl',
                );
            }

            return $adapter;
        });

        // Shopper's SpatieMediaLibraryFileUpload components (products, variants,
        // brands, categories, collections) rely on Filament's default disk; align
        // both Filament upload components with StorageDisk::media() so cPanel
        // never falls back to local disk when running on S3.
        if (class_exists(SpatieMediaLibraryFileUpload::class)) {
            SpatieMediaLibraryFileUpload::configureUsing(
                static fn (SpatieMediaLibraryFileUpload $upload): SpatieMediaLibraryFileUpload => $upload
                    ->disk(static fn (): string => StorageDisk::media()),
            );
        }

        if (class_exists(FileUpload::class)) {
            FileUpload::configureUsing(
                static fn (FileUpload $upload): FileUpload => $upload
                    ->disk(static fn (): string => StorageDisk::media()),
            );
        }
    }

    /**
     * Invalidate versioned catalog/commerce/settings caches immediately when
     * models change via cpanel, CLI seeders, or API operations.
     */
    protected function configureCacheInvalidation(): void
    {
        $flushSetting = static function (Setting $setting): void {
            if (app()->resolved(StoreSettings::class)) {
                app()->make(StoreSettings::class)->flush((string) $setting->key);
            } else {
                resolve(StoreSettings::class)->flush((string) $setting->key);
            }

            CatalogCache::bump(CatalogCache::COMMERCE);
        };
        Setting::saved($flushSetting);
        Setting::deleted($flushSetting);

        // Once committed: a visitor who reads while staff's transaction is still
        // open would store the old rows under the new version.
        $bumpCatalog = static function (): void {
            DB::afterCommit(static fn () => CatalogCache::bump(CatalogCache::CATALOG));
        };
        // Cpanel's price form saves Shopper's Price; model events follow the exact class.
        foreach ([Product::class, ProductVariant::class, Price::class, ShopperPrice::class, Category::class, Brand::class, Collection::class, Channel::class] as $model) {
            $model::saved($bumpCatalog);
            $model::deleted($bumpCatalog);
        }

        $bumpCommerce = static function (): void {
            CatalogCache::bump(CatalogCache::COMMERCE);
        };
        foreach ([PaymentMethod::class, Carrier::class, Currency::class] as $model) {
            $model::saved($bumpCommerce);
            $model::deleted($bumpCommerce);
        }

        $bumpTax = static function (): void {
            CatalogCache::bump(CatalogCache::TAX);
        };
        TaxZone::saved($bumpTax);
        TaxZone::deleted($bumpTax);

        // Which countries the shop sells to is cached for two hours: a zone
        // created, switched on or off or deleted shows at once.
        Zone::saved(static fn () => GetCountriesByZone::flush());
        Zone::deleted(static fn () => GetCountriesByZone::flush());
    }

    /**
     * Named limiters, so routes never share a counter: unnamed `throttle:N,1`
     * keys only by user/IP, so a burst of searches used to lock the same
     * device out of login and password reset. Who is counted comes from
     * RateLimitClient; only webhooks count per address, genuine calls apart
     * from those nobody verified (RateLimitClient::webhook()).
     */
    protected function configureRateLimits(): void
    {
        $byClient = RateLimitClient::key(...);

        // Reachable by guests: limiter => [per client, per address for all of
        // its guests], a minute. A signed-in user has no address ceiling.
        $guestLimits = [
            'mobile-register' => [10, 60],
            'mobile-password-reset' => [5, 60],
            'mobile-search' => [60, 1200],
            'web-search' => [60, 1200],
            'mobile-cart' => [60, 1200],
            'web-cart' => [60, 1200],
            'web-zone' => [30, 600],
        ];

        foreach ($guestLimits as $name => [$perClient, $perAddress]) {
            RateLimiter::for($name, static fn (Request $request): array => RateLimitClient::limits($request, Limit::perMinute($perClient), $perAddress));
        }

        // Behind auth, so counted per user: limiter => a minute.
        $signedInLimits = [
            'mobile-password-change' => 6,
            'mobile-two-factor' => 10,
            'mobile-account-delete' => 5,
            'mobile-place-order' => 20,
            'mobile-sync-payment' => 12,
            'mobile-review' => 10,
            'mobile-review-report' => 10,
            'mobile-verify-resend' => 6,
            'web-review' => 10,
            'web-review-report' => 10,
            'web-sync-payment' => 12,
            'web-password-update' => 6,
            'cpanel-two-factor' => 10,
            'account-address' => 30,
            'account-profile' => 15,
            'account-notification' => 60,
            // Each payment attempt may create a provider payment.
            'checkout-payment' => 10,
            // Cancel, return, payment proof and confirm received, web and app together.
            'order-action' => 10,
        ];

        foreach ($signedInLimits as $name => $perMinute) {
            RateLimiter::for($name, static fn (Request $request): Limit => Limit::perMinute($perMinute)->by($byClient($request)));
        }

        // Opened from a mail, mostly without a session: each link has its own
        // budget. `signed` runs after the limit, but a link whose signature
        // was changed is refused there, before its controller runs.
        RateLimiter::for('web-verify-email', static fn (Request $request): Limit => Limit::perMinute(6)->by(RateLimitClient::link($request)));
        RateLimiter::for('web-signed-invoice', static fn (Request $request): Limit => Limit::perMinute(30)->by(RateLimitClient::link($request)));

        RateLimiter::for('webhook-stripe', static fn (Request $request): Limit => Limit::perMinute(300)->by(
            RateLimitClient::webhook($request, StripeWebhookController::authentic($request)),
        ));

        // The account has its own budget as well, so guesses at one account
        // spread over many clients still stop.
        RateLimiter::for('mobile-login', static function (Request $request): array {
            $limits = RateLimitClient::limits($request, Limit::perMinute(10), 300);
            $email = RateLimitClient::account(RequestText::of($request, 'email'));

            if ($email !== '') {
                $limits[] = Limit::perMinute(10)->by('email:'.$email);
            }

            return $limits;
        });

        // Coupon codes are guessable.
        RateLimiter::for('coupon', static fn (Request $request): array => [
            ...RateLimitClient::limits($request, Limit::perMinute(5)->by('minute:'), 60),
            ...RateLimitClient::limits($request, Limit::perDay(30)->by('day:'), 1000),
        ]);

        // Shared by web and API so an account has one budget across both.
        // Quotes and destination lookups may spend an account-wide provider
        // quota (e.g. a daily rate-API budget): the daily cap keeps one
        // customer (or script) from breaking checkout for everyone else.
        $perMinuteAndDay = static fn (int $perMinute, int $perDay): Closure => static fn (Request $request): array => [
            Limit::perMinute($perMinute)->by('minute:'.$byClient($request)),
            Limit::perDay($perDay)->by('day:'.$byClient($request)),
        ];

        RateLimiter::for('checkout-quote', $perMinuteAndDay(10, 40));
        RateLimiter::for('checkout-destinations', $perMinuteAndDay(30, 300));
        // A tracking lookup spends the same provider quota as checkout quotes.
        // Web taps come through Inertia: answer them with the page's own
        // inline error instead of a bare 429 page.
        $tooManyTracks = static fn (Request $request, array $headers) => $request->expectsJson() && ! $request->header('X-Inertia')
            ? response()->json(['message' => 'Terlalu sering memperbarui pelacakan. Coba lagi nanti.'], 429, $headers)
            : back()->withErrors(['tracking' => 'Terlalu sering memperbarui pelacakan. Coba lagi nanti.']);

        RateLimiter::for('shipment-track', static fn (Request $request): array => [
            Limit::perMinute(6)->by('minute:'.$byClient($request))->response($tooManyTracks),
            Limit::perDay(40)->by('day:'.$byClient($request))->response($tooManyTracks),
        ]);
    }

    protected function configureAuthorization(): void
    {
        Gate::define(
            'override-allocation',
            static fn (User $user, mixed $order = null): bool => $user->isAdmin()
                || self::hasPermission($user, 'orders.override_allocation'),
        );

        Gate::define(
            'manage-order-fulfillment',
            static fn (User $user, mixed $order = null): bool => $user->isAdmin()
                || self::hasPermission($user, 'orders.fulfill'),
        );

        Gate::define(
            'finance-dashboard',
            static fn (User $user): bool => $user->isAdmin()
                || self::hasPermission($user, 'finance.view_dashboard'),
        );

        Gate::define(
            'orders-mark-paid',
            static fn (User $user, mixed $order = null): bool => $user->isAdmin()
                || self::hasPermission($user, 'orders.mark_paid'),
        );

        Gate::define(
            'orders-cancel',
            static fn (User $user, mixed $order = null): bool => $user->isAdmin()
                || self::hasPermission($user, 'orders.cancel'),
        );

        Gate::define(
            'orders-refund',
            static fn (User $user, mixed $order = null): bool => $user->isAdmin()
                || self::hasPermission($user, 'orders.refund'),
        );

        Gate::define(
            'print-shipment-label',
            static fn (User $user, mixed $order = null): bool => $user->isAdmin()
                || self::hasPermission($user, 'orders.fulfill')
                || self::hasPermission($user, 'read_orders')
                || self::hasPermission($user, 'browse_orders'),
        );
    }

    private static function hasPermission(User $user, string $permission): bool
    {
        try {
            return $user->hasPermissionTo($permission);
        } catch (\Throwable) {
            return false;
        }
    }

    protected function configureShopperStaffLogin(): void
    {
        $this->app->bind(ShopperLoginResponse::class, CpanelStaffLoginResponse::class);
        Livewire::listen('call', new RefusePanelLoginEarly);
    }

    /**
     * Logo lookups are extendable: provider modules add their own sources
     * with CarrierLogos::extend() / PaymentLogos::extend() from their service
     * provider, so the core resolvers only know metadata and local files.
     */
    protected function configureShopperLogos(): void
    {
        $this->app->singleton(CarrierLogos::class);
        $this->app->singleton(PaymentLogos::class);

        $this->app->bind('shopper.carrier.logo', static fn (): Closure => static fn (Carrier $carrier): ?string => resolve(CarrierLogos::class)->forCarrier($carrier));
        $this->app->bind('shopper.payment.logo', static fn (): Closure => static fn (PaymentMethod $method): ?string => resolve(PaymentLogos::class)->forMethod($method));
    }
}
