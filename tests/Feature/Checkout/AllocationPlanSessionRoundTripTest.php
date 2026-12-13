<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * D-L1-002 (production readiness, lane L1). The session is JSON-serialised
 * (config/session.php), so the allocation plan the rates page stores comes
 * back as an array on the next request. Saving the courier then treated the
 * plan as missing and re-quoted Komerce Delivery for the cart total after the
 * coupon: the stored quote's grandtotal no longer matched the order lines and
 * Komerce refused to book every couponed order ("grand_total not match with
 * calculated price"). These tests send the session cookie, so every request
 * reads the session back from its store as production does.
 */
final class AllocationPlanSessionRoundTripTest extends TestCase
{
    use RefreshDatabase;

    private const UNIT_PRICE = 104000;

    private Inventory $inventory;

    protected function setUp(): void
    {
        parent::setUp();

        // The quotes are observed at Komerce Delivery.
        $this->requireModules('Komerce');

        $manifest = public_path('build/manifest.json');
        $this->withHeader('X-Inertia-Version', file_exists($manifest) ? hash_file('xxh128', $manifest) : '');

        Cache::flush();
        config()->set('komerce.enabled', true);
        config()->set('komerce.shipping_delivery_api_key', 'delivery-key');
        config()->set('komerce.rajaongkir.delivery_base_url', 'https://delivery.example.invalid');
        config()->set('shopper.shipping.provider', 'komerce');
        Http::preventStrayRequests();
        Http::fake([
            'https://delivery.example.invalid/tariff/api/v1/calculate*' => static fn (ClientRequest $request) => Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    'calculate_reguler' => [[
                        'shipping_name' => 'JNT',
                        'service_name' => 'EZ',
                        'weight' => 0.5,
                        'is_cod' => true,
                        'shipping_cost' => 11000,
                        'shipping_cashback' => 2750,
                        'shipping_cost_net' => 8250,
                        'service_fee' => 0,
                        // Komerce answers item_value + shipping_cost.
                        'grandtotal' => (int) $request['item_value'] + 11000,
                        'etd' => '2-3 day',
                    ]],
                    'calculate_cargo' => [],
                    'calculate_instant' => [],
                ],
            ]),
        ]);

        $currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $carrier = Carrier::query()->create(['name' => 'J&T Express', 'slug' => 'jnt', 'driver' => 'rajaongkir', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);

        $this->inventory = Inventory::factory()->create([
            'is_default' => true,
            'country_id' => $country->id,
            'rajaongkir_origin_id' => '17248',
            'latitude' => -6.7222,
            'longitude' => 108.5508,
        ]);

        Discount::query()->create([
            'code' => 'OCEAN10',
            'is_active' => true,
            'type' => DiscountType::Percentage,
            'value' => 10,
            'apply_to' => DiscountApplyTo::Order->value,
            'min_required' => DiscountRequirement::None->value,
            'eligibility' => DiscountEligibility::Everyone->value,
            'usage_limit' => null,
            'usage_limit_per_user' => false,
            'total_use' => 0,
            'start_at' => now()->subDay(),
            'end_at' => now()->addYear(),
        ]);
    }

    public function test_saving_the_courier_quotes_the_same_goods_value_as_the_rates_page_on_a_couponed_cart(): void
    {
        $this->cartWith([[$this->stockedProduct(), 2]]);
        $this->request('post', route('shop.cart.coupon.store'), ['cart_id' => $this->shownCartId(), 'code' => 'OCEAN10']);
        $this->request('post', route('shop.checkout.shipping-address'), [
            'cart_id' => $this->shownCartId(),
            'first_name' => 'Pembeli',
            'last_name' => 'Satu',
            'street_address' => 'Jl. Senopati No. 10',
            'postal_code' => '12120',
            'city' => 'JAKARTA SELATAN',
            'state' => 'DKI JAKARTA',
            'phone_number' => '081234567890',
            'destination_id' => '17538',
            'destination_label' => 'GUNUNG, KEBAYORAN BARU, JAKARTA SELATAN, DKI JAKARTA, 12120',
            'pin_point' => '-6.236425,106.791492',
        ]);
        $this->request('get', route('shop.checkout.index'));
        $this->request('post', route('shop.checkout.shipping-option'), ['checkout_revision' => $this->checkoutRevision(), 'service_code' => 'jnt:EZ']);

        $goodsValue = 2 * self::UNIT_PRICE;
        $quotedValues = Http::recorded()
            ->map(static fn (array $pair): int => (int) $pair[0]['item_value'])
            ->unique()
            ->values()
            ->all();

        // Every quote declares the goods the parcel carries, the value Store
        // Order later sends as its order lines: never the cart total after the coupon.
        $this->assertSame([$goodsValue], $quotedValues);
        $this->assertSame($goodsValue + 11000, (int) data_get($this->cartCheckout(), 'shipping_option.0.grandtotal'));
    }

    public function test_a_single_courier_is_refused_for_a_cart_that_ships_from_two_warehouses(): void
    {
        $second = Inventory::factory()->create([
            'country_id' => $this->inventory->country_id,
            'rajaongkir_origin_id' => '501',
            'latitude' => -6.2,
            'longitude' => 106.8,
        ]);
        $other = $this->stockedProduct(stock: 0);
        $other->mutateStock($second->id, 5);
        $this->cartWith([[$this->stockedProduct(stock: 1), 1], [$other, 1]]);
        $this->request('post', route('shop.checkout.shipping-address'), [
            'cart_id' => $this->shownCartId(),
            'first_name' => 'Pembeli',
            'last_name' => 'Dua',
            'street_address' => 'Jl. Senopati No. 10',
            'postal_code' => '12120',
            'city' => 'JAKARTA SELATAN',
            'state' => 'DKI JAKARTA',
            'phone_number' => '081234567890',
            'destination_id' => '17538',
            'pin_point' => '-6.236425,106.791492',
        ]);
        $this->request('get', route('shop.checkout.index'));

        $this->withCookie(config('session.cookie'), session()->getId())
            ->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $this->checkoutRevision(), 'service_code' => 'jnt:EZ'])
            ->assertSessionHasErrors(['service_code' => __('Please select a delivery option for all packages.')]);
        $this->assertNull(data_get($this->cartCheckout(), 'shipping_option'));
    }

    /**
     * One storefront request that carries the session cookie, so the session
     * is read back from its store (JSON) as in production.
     *
     * @param  array<string, mixed>  $data
     */
    private function request(string $method, string $uri, array $data = []): void
    {
        $response = $this->withCookie(config('session.cookie'), session()->getId())->{$method}($uri, $data);
        $response->assertSessionHasNoErrors();
        $this->assertLessThan(400, $response->getStatusCode());
    }

    /**
     * A signed-in customer's session cart.
     *
     * @param  list<array{0: Product, 1: int}>  $lines
     */
    private function cartWith(array $lines): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $user->id]);

        foreach ($lines as [$product, $quantity]) {
            CartLine::query()->create([
                'cart_id' => $cart->id,
                'purchasable_type' => $product->getMorphClass(),
                'purchasable_id' => $product->id,
                'quantity' => $quantity,
                'unit_price_amount' => self::UNIT_PRICE,
            ]);
        }

        $this->actingAs($user)->withSession([
            config('shopper.cart.session.key', 'shopper_cart') => $cart->id,
            'zone_country_code' => 'ID',
        ]);
    }

    private function stockedProduct(int $stock = 10): Product
    {
        $product = Product::factory()->standard()->create([
            'published_at' => now()->subDay(),
            'weight_value' => 0.25,
            'weight_unit' => 'kg',
        ]);

        if ($stock > 0) {
            $product->mutateStock($this->inventory->id, $stock);
        }

        Price::query()->create([
            'priceable_type' => $product->getMorphClass(),
            'priceable_id' => $product->id,
            'amount' => self::UNIT_PRICE,
            'currency_id' => Currency::query()->where('code', shopper_currency())->value('id'),
        ]);

        return $product;
    }
}
