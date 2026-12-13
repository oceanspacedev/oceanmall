<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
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
use Tests\TestCase;

/**
 * An order holds the stock rows of everything it reserves in one fixed
 * order (by table, then id) before Shopper reserves the lines in cart order.
 * Two orders of the same products, added to their carts in opposite orders,
 * then wait for each other at the first product instead of each holding the
 * product the other needs (PostgreSQL 40P01; StockLockOrderPostgresTest
 * replays it with two sessions). SQLite drops the FOR UPDATE, so this pins
 * the statement: the products' ids, ascending, before any reservation.
 */
final class StockLockOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_order_holds_its_products_in_id_order_before_shopper_reserves_them_in_cart_order(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $option = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $payment = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->paymentMethods()->attach($payment->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);
        Cache::flush();

        [$first, $second] = array_map(static function () use ($currency, $inventory): Product {
            $product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
            $product->mutateStock($inventory->id, 10);
            Price::query()->create(['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'amount' => 50000, 'currency_id' => $currency->id]);

            return $product;
        }, [1, 2]);

        Sanctum::actingAs(User::factory()->create());
        // The higher id first: Shopper reserves the lines in this order.
        $this->postJson('/api/v1/cart/items', ['product_id' => $second->id, 'quantity' => 1])->assertOk();
        $this->postJson('/api/v1/cart/items', ['product_id' => $first->id, 'quantity' => 1])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-address', [
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
        ])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $option->id])->assertOk();

        $statements = [];
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$statements): void {
            $statements[] = [$query->sql, $query->bindings];
        });

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $payment->id])->assertCreated();

        $products = preg_quote(shopper_table('products'), '/');
        $hold = collect($statements)->search(static fn (array $statement): bool => preg_match('/^select "id" from "'.$products.'" where "id" in \(.+\) order by "id" asc( for update)?$/', $statement[0]) === 1);
        $reserve = collect($statements)->search(static fn (array $statement): bool => str_starts_with($statement[0], 'insert into "'.shopper_table('inventory_histories').'"'));

        $this->assertIsInt($hold, 'The order never held its products before Shopper reserved them.');
        $this->assertIsInt($reserve, 'The order reserved stock.');
        $this->assertLessThan($reserve, $hold, 'The products are held before the first reservation.');
        $this->assertSame([$first->id, $second->id], array_map(intval(...), $statements[$hold][1]), 'The products are held lowest id first.');
        $this->assertSame(2, Order::query()->sole()->items()->count());
    }
}
