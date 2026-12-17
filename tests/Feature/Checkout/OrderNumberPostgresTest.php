<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Tests\PostgresRaceTestCase;

/**
 * Two buyers check out at the same time, with two real sessions
 * (PostgresRaceTestCase; the second one is cart-race-actor.php). The
 * test's order stops right after it inserted its row, and the other
 * buyer's order is placed meanwhile. They buy different products, so the
 * orders share no row to wait for.
 *
 * Each order is numbered from its own id: both are placed, neither waits
 * for the other, and the numbers differ. Before, both counted from the
 * newest committed order and took the same number (8 buyers shared one in
 * a QA run on MySQL); under the unique index the second insert waits for
 * the first order and fails once it commits.
 */
final class OrderNumberPostgresTest extends PostgresRaceTestCase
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

        $currency = $this->sellInRupiah();
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $this->option = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $this->payment = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->paymentMethods()->attach($this->payment->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);

        [$this->first, $this->second] = array_map(static function () use ($currency, $inventory): Product {
            $product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
            $product->mutateStock($inventory->id, 10);
            Price::query()->create(['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'amount' => 50000, 'currency_id' => $currency->id]);

            return $product;
        }, [1, 2]);
    }

    public function test_two_orders_placed_at_the_same_time_get_numbers_of_their_own(): void
    {
        $other = $this->buyerWith($this->second);
        $buyer = $this->buyerWith($this->first);
        $cart = Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->sole();

        $race = $this->orderWhile(
            'insert into "'.shopper_table('orders').'"',
            $cart,
            [...CartCheckout::of($cart)->checkout(), 'payment' => [['id' => $this->payment->id, 'driver' => 'manual', 'title' => 'Transfer Bank']]],
            ['place-order', (string) $other->id, (string) $this->payment->id],
        );

        $this->assertTrue($race['paused'], 'The order inserted its row inside its transaction.');
        $this->assertNull($race['error'], 'The order was refused: '.($race['error']?->getMessage() ?? ''));
        $this->assertSame(201, $race['actor']['status'] ?? null, 'The other order was refused: '.$race['actor_output']);
        $this->assertNull($race['waited_at'], 'The other order waited for this one. Actor: '.$race['actor_output']);

        $orders = Order::query()->orderBy('id')->get();
        $this->assertCount(2, $orders);
        foreach ($orders as $order) {
            $this->assertSame('ORD-'.date('Ymd').'-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT), $order->number);
        }
    }

    /** A buyer whose app cart holds one unit of $product, with the store's courier picked. */
    private function buyerWith(Product $product): User
    {
        Sanctum::actingAs($buyer = User::factory()->create());

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-address', [
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
        ])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();

        return $buyer;
    }
}
