<?php

namespace Tests;

use App\Actions\Checkout\FetchDeliveryRates;
use App\DTO\AllocationPlan;
use App\Integrations\Komerce\KomerceAddon;
use App\Models\CartCheckout;
use App\Shipping\SelectedRate;
use App\Support\CartPricing;
use App\Support\WebCart;
use Database\Seeders\GranularPermissionsSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Fortify\Features;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Shopper\Database\Seeders\PermissionRoleTableSeeder;
use Shopper\Database\Seeders\PermissionsTableSeeder;
use Spatie\Permission\Models\Role;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Capability verdicts and request counters live in the cache; never let
        // one test's observed 401/429 leak into the next.
        Cache::flush();

        // The suite matches executed statements as SQLite and PostgreSQL
        // write them, identifiers in double quotes. MySQL and MariaDB quote
        // with backticks: this listener runs before any a test adds, so each
        // of those reads the same notation.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::listen(static function (QueryExecuted $query): void {
                $query->sql = strtr($query->sql, '`', '"');
            });
        }

        // Keep Feature tests hermetic: local UAT credentials in `.env` must not
        // enable a product-specific integration and change test behavior.
        config([
            'komerce.enabled' => null,
            'komerce.payment_api_key' => '',
            'komerce.shipping_cost_api_key' => '',
            'komerce.shipping_delivery_api_key' => '',
            'komerce.qrisly_api_key' => '',
            'komerce.qrisly_qris_id' => '',
            'komerce.webhook_secret' => '',
            'xendit.secret_key' => '',
            'xendit.callback_token' => '',
            'midtrans.server_key' => '',
            'midtrans.client_key' => '',
            'midtrans.is_production' => null,
            'biteship.api_key' => '',
            'biteship.webhook_secret' => '',
            'kiriminaja.api_key' => '',
            'kiriminaja.webhook_secret' => '',
            // No store setting: the first configured provider sells
            // (App\Support\ActiveProvider); tests that need one set it.
            'shopper.payment.provider' => null,
            'shopper.shipping.provider' => null,
            // Prevent Inertia SSR from calling Vite dev server (public/hot) during HTTP-faked tests.
            'inertia.ssr.enabled' => false,
        ]);
    }

    /**
     * assertSame() for a value read back from a JSON column: the same
     * members with the same values and types, lists in the same order.
     * MySQL stores a JSON object's keys in an order of its own, where
     * PostgreSQL's json and SQLite keep the order written.
     */
    protected function assertSameJson(mixed $expected, mixed $actual, string $message = ''): void
    {
        $this->assertSame(self::membersByKey($expected), self::membersByKey($actual), $message);
    }

    private static function membersByKey(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::membersByKey(...), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /**
     * Shopper registers addons when the panel resolves (once per booted app,
     * i.e. per request in production). Tests configure Komerce keys after
     * boot, so the 'komerce' addon, which only enables itself while a key is
     * configured, is registered here once the test has set its keys.
     */
    protected function registerKomerceAddon(): void
    {
        $panel = app('shopper');

        if (! $panel->hasAddon(KomerceAddon::ID)) {
            $panel->addon(new KomerceAddon);
        }
    }

    /**
     * The total web checkout shows for this test's session, which place order
     * posts as expected_total: the cart's total plus the picked delivery.
     */
    protected function checkoutTotal(): int
    {
        $cart = resolve(CartSessionManager::class)->current();

        if ($cart === null) {
            return 0;
        }

        $shipping = (int) data_get(CartCheckout::of($cart)->shipping_option, '0.price', 0);

        return $cart->lines->isEmpty()
            ? $shipping
            : (int) resolve(CartPricing::class)->quote($cart)->total + $shipping;
    }

    /**
     * The store sells in rupiah, as production does (one zone, Indonesia,
     * IDR): shopper_currency() is IDR from here on. Freight is offered only
     * in the cart's currency, so a fixture of Indonesian couriers sells to
     * rupiah carts.
     */
    protected function sellInRupiah(): Currency
    {
        $idr = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $idr->id]);
        Cache::forget('shopper-setting.default_currency_id');
        Cache::forget('shopper-setting.default_currency');

        return $idr;
    }

    /**
     * The id of the cart a web page loaded now shows (null when it shows
     * none), which a cart-wide write from that page sends as `cart_id`
     * (WebCart::shown()).
     */
    protected function shownCartId(): ?int
    {
        return resolve(WebCart::class)->current()?->id;
    }

    /**
     * The checkout version a checkout page loaded now shows for the
     * session's cart (CartCheckout::version()), which place order sends back.
     */
    protected function checkoutRevision(): string
    {
        $cart = resolve(CartSessionManager::class)->current();

        return $cart === null ? '' : CartCheckout::of($cart)->version();
    }

    /**
     * The checkout stored for a cart (by default the session's, else the
     * only open one): address, picked delivery and plan.
     *
     * @return array<string, mixed>
     */
    protected function cartCheckout(?Cart $cart = null): array
    {
        $cart ??= resolve(CartSessionManager::class)->current() ?? Cart::query()->whereNull('completed_at')->sole();

        return CartCheckout::of($cart)->checkout();
    }

    /**
     * Stores a checkout for the cart as checkout would: the address saved,
     * then the delivery picked for it. Returns it with its payment, as place
     * order hands it to CreateOrder.
     *
     * @param  array<string, mixed>  $checkout  shipping_address, shipping_option, shipping_options_by_shipment, allocation_plan, payment
     * @return array<string, mixed>
     */
    protected function storeCheckout(Cart $cart, array $checkout): array
    {
        if (is_array($checkout['shipping_address'] ?? null)) {
            CartCheckout::saveAddress($cart, $checkout['shipping_address']);
        }

        if (array_intersect_key($checkout, ['shipping_option' => true, 'shipping_options_by_shipment' => true, 'allocation_plan' => true]) !== []) {
            $this->assertTrue(CartCheckout::of($cart)->pickDelivery(
                $checkout['shipping_option'] ?? [],
                $checkout['shipping_options_by_shipment'] ?? [],
                AllocationPlan::from($checkout['allocation_plan'] ?? null),
            ), 'The delivery is stored for the address.');
        }

        return [...CartCheckout::of($cart)->checkout(), ...array_intersect_key($checkout, ['payment' => true])];
    }

    /**
     * A store delivery option (a manual carrier's zone option) at this price,
     * as checkout stores the buyer's pick of it: the order places only a
     * delivery checkout offers.
     *
     * @return array<string, mixed>
     */
    protected function pickedStoreOption(Zone $zone, int $countryId, int $price): array
    {
        $carrier = Carrier::query()->create(['slug' => 'kurir-toko', 'name' => 'Kurir Toko', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $option = CarrierOption::query()->create([
            'carrier_id' => $carrier->id,
            'zone_id' => $zone->id,
            'name' => 'Reguler',
            'price' => $price,
            'is_enabled' => true,
        ]);

        $quoted = SelectedRate::pick(resolve(FetchDeliveryRates::class)->handle(['country_id' => $countryId], []), $option->id);
        $this->assertIsArray($quoted, 'Checkout offers the store option.');

        return SelectedRate::fromQuote($quoted);
    }

    /**
     * Seed Shopper settings + permissions so /cpanel Dashboard middleware passes
     * for admins and fails cleanly (403) for non-admins.
     */
    protected function configureShopperCpanel(): void
    {
        Setting::query()->updateOrCreate(['key' => 'email'], ['value' => 'ops@oceanmall.test']);
        Setting::query()->updateOrCreate(['key' => 'street_address'], ['value' => 'Jl. Test 1']);
        Cache::forget('shopper-setting.email');
        Cache::forget('shopper-setting.street_address');

        Role::query()->firstOrCreate([
            'name' => config('shopper.admin.roles.admin'),
            'guard_name' => 'web',
        ]);

        $this->seed(PermissionsTableSeeder::class);
        $this->seed(PermissionRoleTableSeeder::class);
        $this->seed(GranularPermissionsSeeder::class);
    }

    /**
     * Fake Komerce Payment HTTP, always including GET /methods so checkout
     * tests do not leak a real request when the official catalog is consulted.
     *
     * @param  array<string, mixed>  $routes
     */
    protected function fakeKomercePaymentHttp(array $routes = []): void
    {
        Http::fake(array_merge([
            'https://payment.example.invalid/user/api/v1/user/methods' => Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    [
                        'payment_type' => 'va',
                        'bank_code' => 'BCA',
                        'min_amount' => 10000,
                        'max_amount' => 999999999,
                        'logo_url' => 'https://example.invalid/bca.png',
                    ],
                    [
                        'payment_type' => 'qris',
                        'bank_code' => '',
                        'min_amount' => 10000,
                        'max_amount' => 10000000,
                    ],
                ],
            ]),
        ], $routes));
    }

    /**
     * Generic tests that exercise a provider module (app/Integrations/<Name>)
     * call this first: with the module removed (provider line and folder) they
     * are skipped instead of failing, so a pure Shopper store keeps a green
     * suite. Tests that only make sense with the module live in
     * tests/{Feature,Unit}/<Name> and are deleted together with it.
     */
    protected function requireModules(string ...$modules): void
    {
        foreach ($modules as $module) {
            $provider = "App\\Integrations\\{$module}\\{$module}ServiceProvider";

            // By name only: class_exists() would autoload, and an optimized
            // classmap still lists a deleted module until composer dump-autoload.
            if (! array_key_exists($provider, $this->app->getLoadedProviders())) {
                $this->markTestSkipped("Needs the {$module} provider module (app/Integrations/{$module}).");
            }
        }
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
