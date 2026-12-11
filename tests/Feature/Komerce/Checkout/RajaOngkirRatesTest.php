<?php

declare(strict_types=1);

namespace Tests\Feature\Komerce\Checkout;

use App\Actions\Checkout\FetchDeliveryRates;
use App\CheckoutSession;
use App\Models\User;
use App\Shipping\ShippingQuoteContext;
use App\Shipping\ShippingQuoteFailure;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Shopper\Cart\CartManager;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Product;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

final class RajaOngkirRatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Raw X-Inertia requests get a 409 (asset-version mismatch) once a Vite
        // manifest exists, because they carry no version. Send the version the
        // Inertia middleware computes so these requests are accepted.
        $manifest = public_path('build/manifest.json');
        $this->withHeader(
            'X-Inertia-Version',
            file_exists($manifest) ? hash_file('xxh128', $manifest) : '',
        );
    }

    private function fakeRajaOngkirConfig(): void
    {
        config()->set('komerce.shipping_cost_api_key', 'test-komerce-key');
        config()->set('komerce.rajaongkir.cost_base_url', 'https://shipping.example.invalid');
    }

    private function seedCountryZoneInventory(): array
    {
        $country = Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true]);
        $zone->countries()->attach($country->id);

        foreach (['jne' => 'JNE Express', 'jnt' => 'J&T Express'] as $slug => $name) {
            $carrier = Carrier::query()->create([
                'slug' => $slug,
                'name' => $name,
                'driver' => 'rajaongkir',
                'is_enabled' => true,
            ]);
            $zone->carriers()->attach($carrier->id);
        }

        $inventory = Inventory::factory()->create([
            'country_id' => $country->id,
            'is_default' => true,
            'rajaongkir_origin_id' => '501',
        ]);

        return [$country, $zone, $inventory];
    }

    private function fakeCartManager(): void
    {
        $this->app->instance(CartManager::class, new class
        {
            public function addAddress(Cart $cart): void {}

            public function calculate(Cart $cart): object
            {
                return (object) [
                    'total' => 100000,
                    'taxTotal' => 0,
                    'discountTotal' => 0,
                ];
            }
        });
    }

    private function fakeDomesticCostResponse(): void
    {
        Http::fake([
            'https://shipping.example.invalid/api/v1/calculate/domestic-cost' => Http::response([
                'meta' => [
                    'code' => 200,
                    'message' => 'Success',
                ],
                'data' => [
                    [
                        'name' => 'Jalur Nugraha Ekakurir (JNE)',
                        'code' => 'jne',
                        'service' => 'REG',
                        'description' => 'Layanan Reguler',
                        'cost' => 18000,
                        'etd' => '2-3',
                    ],
                    [
                        'name' => 'J&T Express',
                        'code' => 'jnt',
                        'service' => 'EZ',
                        'description' => 'Regular Service',
                        'cost' => 16000,
                        'etd' => '3',
                    ],
                ],
            ]),
        ]);
    }

    public function test_checkout_delivery_options_include_rajaongkir_rates_from_default_inventory(): void
    {
        $this->fakeRajaOngkirConfig();

        $user = User::factory()->create();
        [$country, , $inventory] = $this->seedCountryZoneInventory();

        $cart = Cart::query()->create([
            'currency_code' => 'IDR',
            'customer_id' => $user->id,
        ]);
        $product = Product::factory()->standard()->create([
            'name' => 'Kopi Cirebon',
            'weight_value' => 75,
            'weight_unit' => 'g',
        ]);
        $product->mutateStock($inventory->id, 10);
        CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'quantity' => 2,
            'unit_price_amount' => 50000,
        ]);

        $this->fakeCartManager();
        $this->fakeDomesticCostResponse();

        $this->actingAs($user)
            ->withSession([
                config('shopper.cart.session.key', 'shopper_cart') => $cart->id,
                CheckoutSession::KEY => [
                    'shipping_address' => [
                        'first_name' => 'Budi',
                        'last_name' => 'Santoso',
                        'street_address' => 'Jl. Merdeka 1',
                        'postal_code' => '10110',
                        'city' => 'Jakarta',
                        'country_id' => $country->id,
                        'phone_number' => '081234567890',
                        'rajaongkir_destination_id' => '114',
                    ],
                ],
            ])
            ->get(route('shop.checkout.index', ['step' => 2]), ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.deliveryOptions.0.service_code', 'jne:REG')
            ->assertJsonPath('props.deliveryOptions.0.service_name', 'REG')
            ->assertJsonPath('props.deliveryOptions.0.amount', 18000)
            ->assertJsonPath('props.deliveryOptions.0.currency', 'IDR')
            ->assertJsonPath('props.deliveryOptions.0.carrier_code', 'jne')
            ->assertJsonPath('props.deliveryOptions.0.carrier_name', 'JNE Express')
            ->assertJsonPath('props.deliveryOptions.0.estimated_days', '2-3')
            ->assertJsonPath('props.deliveryOptions.1.service_code', 'jnt:EZ');

        Http::assertSent(function (ClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://shipping.example.invalid/api/v1/calculate/domestic-cost'
                && $request->hasHeader('key', 'test-komerce-key')
                && (string) $request['origin'] === '501'
                && (string) $request['destination'] === '114'
                && (int) $request['weight'] === 150
                && $request['courier'] === 'jne:jnt';
        });
    }

    public function test_saving_shipping_address_persists_rajaongkir_destination_id_for_delivery_rates(): void
    {
        $this->fakeRajaOngkirConfig();

        $user = User::factory()->create();
        [$country, , $inventory] = $this->seedCountryZoneInventory();

        $cart = Cart::query()->create([
            'currency_code' => 'IDR',
            'customer_id' => $user->id,
        ]);
        $product = Product::factory()->standard()->create([
            'name' => 'Kopi Cirebon',
            'weight_value' => 75,
            'weight_unit' => 'g',
        ]);
        $product->mutateStock($inventory->id, 10);
        CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'quantity' => 2,
            'unit_price_amount' => 50000,
        ]);

        $this->fakeCartManager();
        $this->fakeDomesticCostResponse();

        $this->actingAs($user)
            ->withSession([
                config('shopper.cart.session.key', 'shopper_cart') => $cart->id,
                'zone_country_code' => $country->cca2,
            ])
            ->post(route('shop.checkout.shipping-address'), [
                'first_name' => 'Budi',
                'last_name' => 'Santoso',
                'street_address' => 'Jl. Merdeka 1',
                'postal_code' => '10110',
                'city' => 'Jakarta',
                'state' => 'DKI Jakarta',
                'phone_number' => '081234567890',
                'rajaongkir_destination_id' => '114',
            ])
            ->assertRedirect(route('shop.checkout.index'))
            ->assertSessionHas(CheckoutSession::SHIPPING_ADDRESS.'.destination_id', '114');

        $this->get(route('shop.checkout.index', ['step' => 2]), ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.deliveryOptions.0.service_code', 'jne:REG');

        Http::assertSent(function (ClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://shipping.example.invalid/api/v1/calculate/domestic-cost'
                && (string) $request['destination'] === '114'
                && (int) $request['weight'] === 150;
        });
    }

    public function test_rajaongkir_rates_send_metric_kg_packages_as_grams_for_heavy_products(): void
    {
        $this->fakeRajaOngkirConfig();

        $user = User::factory()->create();
        [$country, , $inventory] = $this->seedCountryZoneInventory();

        $cart = Cart::query()->create([
            'currency_code' => 'IDR',
            'customer_id' => $user->id,
        ]);
        $product = Product::factory()->standard()->create([
            'name' => 'Industrial Grinder',
            'weight_value' => 150,
            'weight_unit' => 'kg',
        ]);
        $product->mutateStock($inventory->id, 10);
        CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'quantity' => 1,
            'unit_price_amount' => 100000,
        ]);

        $this->fakeCartManager();
        $this->fakeDomesticCostResponse();

        $this->actingAs($user)
            ->withSession([
                config('shopper.cart.session.key', 'shopper_cart') => $cart->id,
                CheckoutSession::KEY => [
                    'shipping_address' => [
                        'first_name' => 'Budi',
                        'last_name' => 'Santoso',
                        'street_address' => 'Jl. Merdeka 1',
                        'postal_code' => '10110',
                        'city' => 'Jakarta',
                        'country_id' => $country->id,
                        'phone_number' => '081234567890',
                        'rajaongkir_destination_id' => '114',
                    ],
                ],
            ])
            ->get(route('shop.checkout.index', ['step' => 2]), ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.deliveryOptions.0.service_code', 'jne:REG');

        Http::assertSent(function (ClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://shipping.example.invalid/api/v1/calculate/domestic-cost'
                && (int) $request['weight'] === 150000;
        });
    }

    public function test_fetch_delivery_rates_returns_empty_when_cost_is_enabled_but_origin_is_missing(): void
    {
        $this->fakeRajaOngkirConfig();
        Http::fake();

        $country = Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true]);
        $zone->countries()->attach($country->id);

        $rates = resolve(FetchDeliveryRates::class)->handle([
            'country_id' => $country->id,
            'rajaongkir_destination_id' => '114',
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
            'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '10110',
            'city' => 'Jakarta',
        ], []);

        $this->assertSame([], $rates);
        Http::assertNothingSent();
    }

    public function test_first_429_immediately_classifies_quote_failure_as_quota_and_renders_hint(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-13 15:00:00', 'Asia/Jakarta'));

        $this->fakeRajaOngkirConfig();
        $user = User::factory()->create();
        [$country, , $inventory] = $this->seedCountryZoneInventory();

        $cart = Cart::query()->create([
            'currency_code' => 'IDR',
            'customer_id' => $user->id,
        ]);
        $product = Product::factory()->standard()->create([
            'name' => 'Kopi Cirebon',
            'weight_value' => 500,
            'weight_unit' => 'g',
        ]);
        $product->mutateStock($inventory->id, 10);
        CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'quantity' => 1,
            'unit_price_amount' => 50000,
        ]);

        $this->fakeCartManager();
        Http::fake([
            'https://shipping.example.invalid/api/v1/calculate/domestic-cost' => Http::response(
                ['meta' => ['code' => 429, 'message' => 'Daily request limit exceeded']],
                429,
            ),
        ]);

        $response = $this->actingAs($user)
            ->withSession([
                config('shopper.cart.session.key', 'shopper_cart') => $cart->id,
                CheckoutSession::KEY => [
                    'shipping_address' => [
                        'first_name' => 'Budi',
                        'last_name' => 'Santoso',
                        'street_address' => 'Jl. Merdeka 1',
                        'postal_code' => '10110',
                        'city' => 'Jakarta',
                        'country_id' => $country->id,
                        'phone_number' => '081234567890',
                        'destination_id' => '114',
                        'destination_driver' => 'rajaongkir',
                    ],
                ],
            ])
            ->get(route('shop.checkout.index', ['step' => 2]), ['X-Inertia' => 'true'])
            ->assertOk();

        $failure = resolve(ShippingQuoteContext::class)->lastFailure();
        $this->assertNotNull($failure);
        $this->assertSame(ShippingQuoteFailure::QUOTA, $failure->reason);
        $this->assertTrue($failure->isQuota());
        $this->assertSame('2026-10-14 00:00', $failure->retryAfter?->copy()->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'));
        $this->assertStringContainsString('Batas cek ongkir harian', (string) $response->json('props.shippingRatesHint'));

        CarbonImmutable::setTestNow();
    }
}
