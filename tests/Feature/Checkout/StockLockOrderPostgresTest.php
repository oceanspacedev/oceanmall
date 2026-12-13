<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Tests\PostgresRaceTestCase;

/**
 * Two buyers order the same two products, added to their carts in opposite
 * orders, on PostgreSQL with two real sessions (PostgresRaceTestCase; the
 * second one is cart-race-actor.php). Shopper reserves the stock line by
 * line in cart order, locking each product row FOR UPDATE.
 *
 * The order holds every product it reserves first, lowest id first, so the
 * second order waits at the first product holding no product row, and both
 * orders are placed. Before, the first order held B and the second held A;
 * each then waited for the other's product and PostgreSQL aborted one of
 * them (40P01).
 */
final class StockLockOrderPostgresTest extends PostgresRaceTestCase
{
    private CarrierOption $option;

    private PaymentMethod $payment;

    private Product $first;

    private Product $second;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        // Checkout sells in IDR only (CheckoutCurrency): shopper_currency() is IDR.
        $this->sellInRupiah();
        $currency = Currency::query()->where('code', shopper_currency())->first()
            ?? Currency::factory()->create(['code' => shopper_currency(), 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $this->option = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $this->payment = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->paymentMethods()->attach($this->payment->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);

        [$this->first, $this->second] = array_map(static function () use ($currency, $inventory): Product {
            $product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
            $product->mutateStock($inventory->id, 10);
            Price::query()->create(['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'amount' => 50000, 'currency_id' => $currency->id]);

            return $product;
        }, [1, 2]);
    }

    public function test_two_orders_of_the_same_products_in_opposite_cart_orders_are_both_placed(): void
    {
        $other = $this->buyerWith([$this->first, $this->second]);
        $buyer = $this->buyerWith([$this->second, $this->first]);
        $cart = Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->sole();

        $products = preg_quote(shopper_table('products'), '/');
        $race = $this->orderWhile(
            static fn (QueryExecuted $query): bool => preg_match('/^select .* from "'.$products.'" .*for update$/', $query->sql) === 1,
            $cart,
            [...CartCheckout::of($cart)->checkout(), 'payment' => [['id' => $this->payment->id, 'driver' => 'manual', 'title' => 'Transfer Bank']]],
            ['place-order', (string) $other->id, (string) $this->payment->id],
        );

        $this->assertTrue($race['paused'], 'The order locked a product inside its transaction.');
        $this->assertNull($race['error'], 'The order was aborted: '.($race['error']?->getMessage() ?? ''));
        $this->assertSame(201, $race['actor']['status'] ?? null, 'The other order was aborted: '.$race['actor_output']);
        $this->assertMatchesRegularExpression(
            '/^select "id" from "'.$products.'" where "id" in \(.+\) order by "id" asc for update$/',
            (string) $race['waited_at'],
            'The other order waits at its first product, holding none. Actor: '.$race['actor_output'],
        );

        $this->assertSame(2, Order::query()->count());
        foreach ([$this->first, $this->second] as $product) {
            $this->assertSame(8, $product->fresh()->stock, 'Each order reserved one unit of each product.');
        }
    }

    /**
     * A buyer whose app cart holds one unit of each product, added in this
     * order, with the store's courier picked.
     *
     * @param  list<Product>  $products
     */
    private function buyerWith(array $products): User
    {
        Sanctum::actingAs($buyer = User::factory()->create());

        foreach ($products as $product) {
            $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1])->assertOk();
        }

        $this->postJson('/api/v1/checkout/shipping-address', [
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
        ])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();

        return $buyer;
    }
}
