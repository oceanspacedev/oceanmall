<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Actions\GetCountriesByZone;
use App\Actions\ZoneSessionManager;
use App\Models\Channel;
use App\Payment\PaymentMethodCatalog;
use App\Shipping\Contracts\PresentsCarriers;
use App\Shipping\ShippingCapabilities;
use App\Support\CartOwner;
use App\Support\CatalogCache;
use App\Support\EnabledCarriers;
use App\Support\LegalContent;
use App\Support\StoreIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Inertia\Middleware;
use InvalidArgumentException;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\Category;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Payment\Services\PaymentProcessingService;
use Shopper\Shipping\Facades\Shipping;
use Throwable;

class HandleInertiaRequests extends Middleware
{
    /**
     * @var string
     */
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user()?->append('full_name'),
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'info' => fn () => $request->session()->get('info'),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'shop' => fn (): array => $this->shopProps(),
            'notificationsUnreadCount' => fn (): int => $request->user()
                ? $request->user()->unreadNotifications()->count()
                : 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function shopProps(): array
    {
        // Counted from one snapshot, the cart checked as the session's
        // (CartOwner::snapshot()): a page load waits for no cart lock.
        // A brand-new anonymous session with no cart id and no prior live
        // session in the store cannot own a cart yet, so skip the empty
        // REPEATABLE READ transaction and JSON scan.
        $cartKey = (string) config('shopper.cart.session.key', 'shopper_cart');
        $canHoldCart = Auth::check()
            || session()->has($cartKey)
            || CartOwner::loadedSessionKey() !== null;

        [$cartId, $cartCount] = $canHoldCart
            ? CartOwner::web()->snapshot(static fn (?Cart $cart): array => [
                $cart?->getKey(),
                (int) ($cart?->lines()->sum('quantity') ?? 0),
            ])
            : [null, 0];
        $zone = ZoneSessionManager::ensureSession();
        $topCategories = $this->topCategories(6, 'footer');
        $footerCommerce = $this->footerCommerceData();

        return [
            'cart_count' => $cartCount,
            // The cart this page shows: the country switch sends it back
            // (WebCart::shown()), so a page left open moves no other cart.
            'cart_id' => $cartId,
            'zone' => $zone ? [
                'country_code' => $zone->countryCode,
                'country_name' => $zone->countryName,
                'currency_code' => $zone->currencyCode,
                'zone_id' => $zone->zoneId,
            ] : null,
            'currency' => $zone?->currencyCode ?? current_currency(),
            'channels' => CatalogCache::remember(
                CatalogCache::CATALOG,
                'enabled_channels',
                3600,
                static fn (): array => Channel::query()
                    ->scopes('enabled')
                    ->select('id', 'name', 'slug')
                    ->get()
                    ->toArray(),
            ),
            'available_zones' => fn (): array => resolve(GetCountriesByZone::class)->handle()->values()->toArray(),
            'tax_label' => current_tax_label(),
            'nav_categories' => array_slice($topCategories, 0, 4),
            'footer_categories' => $topCategories,
            'payment_methods' => $footerCommerce['payment_methods'],
            'shipping_couriers' => $footerCommerce['shipping_couriers'],
            'legal' => resolve(LegalContent::class)->links(),
            'seller' => StoreIdentity::current(),
            'mobile_apps' => $this->mobileAppLinks(),
        ];
    }

    /**
     * Footer download badges: only an http(s) URL from the environment counts.
     *
     * @return array{play_store: string|null, app_store: string|null}
     */
    private function mobileAppLinks(): array
    {
        return [
            'play_store' => $this->safeHttpUrl(config('app.mobile_apps.play_store')),
            'app_store' => $this->safeHttpUrl(config('app.mobile_apps.app_store')),
        ];
    }

    private function safeHttpUrl(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $url = trim($value);

        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) ? $url : null;
    }

    /**
     * Payment logos & shipping couriers advertised in the storefront footer,
     * computed under a single cached catalog signature instead of running
     * repeated DB queries to build two separate cache keys.
     *
     * @return array{
     *     payment_methods: array<int, array{key: string, title: string, logo: string|null, driver: string}>,
     *     shipping_couriers: array<int, array{code: string, label: string, logo: string|null}>
     * }
     */
    private function footerCommerceData(): array
    {
        return CatalogCache::remember(
            CatalogCache::COMMERCE,
            'footer_commerce.v7',
            60,
            function (): array {
                $catalog = new PaymentMethodCatalog;
                $owners = $this->quotingCarrierDrivers();
                $signature = $this->commerceCatalogSignature($catalog->signature(), $owners);

                return [
                    'payment_methods' => $this->footerPaymentMethods($catalog, $signature),
                    'shipping_couriers' => $this->footerShippingCouriers($owners, $signature),
                ];
            },
        );
    }

    /**
     * Payment logos shown in the storefront footer (enabled cpanel payment methods).
     *
     * @return array<int, array{key: string, title: string, logo: string|null, driver: string}>
     */
    private function footerPaymentMethods(PaymentMethodCatalog $catalog, string $signature): array
    {
        return Cache::remember(
            'footer.payment_methods.v6.'.$signature,
            600,
            function () use ($catalog): array {
                $service = resolve(PaymentProcessingService::class);

                return PaymentMethod::query()
                    ->where('is_enabled', true)
                    ->orderBy('id')
                    ->get()
                    // Same availability rule as checkout, for every driver.
                    ->filter(fn (PaymentMethod $method): bool => $catalog->available($method))
                    ->map(function (PaymentMethod $method) use ($service, $catalog): array {
                        try {
                            $logo = $service->getLogoUrl($method);
                        } catch (InvalidArgumentException) {
                            $logo = null;
                        }

                        // A provider catalog entry carries the official name and logo.
                        $entry = $catalog->entry($method);

                        return [
                            'key' => (string) $method->slug,
                            'title' => $entry['display_name'] ?? (string) $method->title,
                            'logo' => $entry['logo_url'] ?? $logo,
                            'driver' => (string) ($method->driver ?? 'manual'),
                        ];
                    })
                    ->values()
                    ->all();
            },
        );
    }

    /**
     * Couriers advertised in the footer: the enabled carriers of the drivers
     * that quote checkout rates (each driver may relabel or hide its own
     * carriers, PresentsCarriers), or the store's manual carriers when no
     * provider quotes.
     *
     * @param  list<string>  $owners
     * @return array<int, array{code: string, label: string, logo: string|null}>
     */
    private function footerShippingCouriers(array $owners, string $signature): array
    {
        /** @var \Closure(Carrier): ?string $logoResolver */
        $logoResolver = app('shopper.carrier.logo');

        return Cache::remember(
            'footer.shipping_couriers.v5.'.$signature,
            600,
            function () use ($owners, $logoResolver): array {
                // Checkout offers provider quotes when a provider quotes, and the
                // store's own (manual) carriers otherwise: advertise the same set.
                $shown = $owners !== [] ? $owners : ['manual'];
                $rows = [];

                foreach (EnabledCarriers::forDisplay() as $carrier) {
                    $driverCode = filled($carrier->driver) ? (string) $carrier->driver : 'manual';

                    if (! in_array($driverCode, $shown, true)) {
                        continue;
                    }

                    $row = ['code' => strtolower((string) $carrier->slug), 'label' => (string) $carrier->name];
                    $driver = $driverCode !== 'manual' ? $this->shippingDriver($driverCode) : null;

                    if ($driver instanceof PresentsCarriers) {
                        $row = $driver->presentCarrier($carrier);
                    }

                    if ($row !== null) {
                        $rows[] = [...$row, 'logo' => $logoResolver($carrier)];
                    }
                }

                return $rows;
            },
        );
    }

    /**
     * Carrier-owning drivers whose carriers checkout quotes right now.
     *
     * @return list<string>
     */
    private function quotingCarrierDrivers(): array
    {
        return array_keys(resolve(ShippingCapabilities::class)->quoteChains());
    }

    private function shippingDriver(string $code): ?object
    {
        try {
            return Shipping::driver($code);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  list<string>  $quotingDrivers
     */
    private function commerceCatalogSignature(string $readyPaymentDrivers, array $quotingDrivers): string
    {
        $paymentIds = PaymentMethod::query()
            ->where('is_enabled', true)
            ->orderBy('id')
            ->pluck('id')
            ->implode(',');

        $carrierSlugs = EnabledCarriers::forDisplay()
            ->pluck('slug')
            ->map(static fn (mixed $slug): string => strtolower((string) $slug))
            ->implode(',');

        return $readyPaymentDrivers
            .'.'.implode('+', $quotingDrivers)
            .'.'.$paymentIds
            .'.'.$carrierSlugs;
    }

    /**
     * @return array<int, array{id: int, name: string, slug: string}>
     */
    private function topCategories(int $limit, string $cacheKey): array
    {
        return Cache::remember(
            "{$cacheKey}.categories.".app()->getLocale().".{$limit}",
            7200,
            fn (): array => Category::query()
                ->scopes('enabled')
                ->whereNull('parent_id')
                ->orderBy('position')
                ->take($limit)
                ->get(['id', 'name', 'slug'])
                ->map(fn (Category $category): array => [
                    'id' => $category->id,
                    'name' => $category->name,
                    'slug' => $category->slug,
                ])
                ->all(),
        );
    }
}
