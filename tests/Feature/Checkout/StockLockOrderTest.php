<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Product\SaveBundle;
use App\Models\Product;
use App\Models\ProductVariant;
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
 * An order holds the stock rows of everything it reserves in the store's
 * one stock lock order (App\Support\StockLock: products by id, then
 * variants by id) before Shopper reserves the lines in cart order. Two
 * orders of the same products added in opposite orders, or an order and a
 * staff allocation move, then wait at the first row instead of each holding
 * a row the other needs (PostgreSQL 40P01; StockLockOrderPostgresTest and
 * StaffMoveDuringOrderPostgresTest replay them with two sessions). SQLite
 * drops the FOR UPDATE, so this pins the statements.
 *
 * Before, the order locked by table name: sh_product_variants before
 * sh_products, the reverse of a staff move of a product and then a variant.
 * A bundle's components are held in the same pass (App\Stock).
 */
final class StockLockOrderTest extends TestCase
{
    use RefreshDatabase;

    private Currency $currency;

    private Inventory $inventory;

    private CarrierOption $option;

    private PaymentMethod $payment;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $this->currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $this->currency->id]);
        $zone->countries()->attach($country->id);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $this->option = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $this->payment = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->paymentMethods()->attach($this->payment->id);
        $this->inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $this->currency->id]);
        Cache::flush();
    }

    public function test_an_order_holds_its_products_in_id_order_before_shopper_reserves_them_in_cart_order(): void
    {
        [$first, $second] = [$this->stockedProduct(), $this->stockedProduct()];

        // The higher id first: Shopper reserves the lines in this order.
        $statements = $this->placeOrderOf([['product_id' => $second->id], ['product_id' => $first->id]]);

        $hold = $this->lockOf($statements, shopper_table('products'));
        $reserve = $this->firstReservation($statements);

        $this->assertIsInt($hold, 'The order never held its products before Shopper reserved them.');
        $this->assertIsInt($reserve, 'The order reserved stock.');
        $this->assertLessThan($reserve, $hold, 'The products are held before the first reservation.');
        $this->assertSame([$first->id, $second->id], array_map(intval(...), $statements[$hold][1]), 'The products are held lowest id first.');
        $this->assertSame(2, Order::query()->sole()->items()->count());
    }

    public function test_an_order_holds_a_product_before_a_variant_whatever_the_cart_order(): void
    {
        $phone = $this->stockedProduct();
        $black = ProductVariant::query()->create(['product_id' => $phone->id, 'name' => 'Hitam', 'sku' => 'PH-BLK', 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $black->mutateStock($this->inventory->id, 10);
        Price::query()->create(['priceable_type' => $black->getMorphClass(), 'priceable_id' => $black->id, 'amount' => 50000, 'currency_id' => $this->currency->id]);
        $lamp = $this->stockedProduct();

        // The variant first in the cart, and its table name sorts first.
        $statements = $this->placeOrderOf([['product_id' => $phone->id, 'variant_id' => $black->id], ['product_id' => $lamp->id]]);

        $products = $this->lockOf($statements, shopper_table('products'));
        $variants = $this->lockOf($statements, shopper_table('product_variants'));
        $reserve = $this->firstReservation($statements);

        $this->assertIsInt($products, 'The order held the product.');
        $this->assertIsInt($variants, 'The order held the variant.');
        $this->assertLessThan($variants, $products, 'The product is held before the variant: a staff move takes them in that order.');
        $this->assertLessThan($reserve, $variants, 'Both are held before the first reservation.');
        $this->assertSame([$lamp->id], array_map(intval(...), $statements[$products][1]));
        $this->assertSame([$black->id], array_map(intval(...), $statements[$variants][1]));
    }

    /**
     * A bundle's stock is its components': their rows come with it, in the
     * same one pass (products by id, then variants by id), before Shopper
     * reserves the bundle and takes their stock.
     */
    public function test_an_order_holds_a_bundles_components_with_it_in_one_pass(): void
    {
        $lamp = $this->stockedProduct();
        $bundle = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        Price::query()->create(['priceable_type' => $bundle->getMorphClass(), 'priceable_id' => $bundle->id, 'amount' => 90000, 'currency_id' => $this->currency->id]);
        $bulb = $this->stockedProduct();
        $phone = $this->stockedProduct();
        $cable = ProductVariant::query()->create(['product_id' => $phone->id, 'name' => 'Kabel', 'sku' => 'PH-CBL', 'weight_value' => 0.1, 'weight_unit' => 'kg']);
        $cable->mutateStock($this->inventory->id, 10);
        resolve(SaveBundle::class)->handle($bundle, [
            ['type' => $cable->getMorphClass(), 'id' => $cable->id, 'quantity' => 2],
            ['type' => $bulb->getMorphClass(), 'id' => $bulb->id, 'quantity' => 1],
        ]);

        $statements = $this->placeOrderOf([['product_id' => $bundle->id], ['product_id' => $lamp->id]]);

        $products = $this->lockOf($statements, shopper_table('products'));
        $variants = $this->lockOf($statements, shopper_table('product_variants'));
        $reserve = $this->firstReservation($statements);

        $this->assertIsInt($products, 'The order held its products in one statement.');
        $this->assertIsInt($variants, 'The order held the bundle\'s variant in one statement.');
        $this->assertSame([$lamp->id, $bundle->id, $bulb->id], array_map(intval(...), $statements[$products][1]), 'The bundle\'s product component is held with the products, lowest id first.');
        $this->assertSame([$cable->id], array_map(intval(...), $statements[$variants][1]));
        $this->assertLessThan($variants, $products);
        $this->assertLessThan($reserve, $variants, 'Every row is held before the first reservation.');
        $this->assertSame(8, $cable->fresh()->stock, 'The bundle took two cables.');
        $this->assertSame(9, $bulb->fresh()->stock);
    }

    /**
     * Places the app order of these lines and returns every statement it ran.
     *
     * @param  list<array<string, int>>  $lines
     * @return list<array{0: string, 1: array<int, mixed>}>
     */
    private function placeOrderOf(array $lines): array
    {
        Sanctum::actingAs(User::factory()->create());

        foreach ($lines as $line) {
            $this->postJson('/api/v1/cart/items', [...$line, 'quantity' => 1])->assertOk();
        }

        $this->postJson('/api/v1/checkout/shipping-address', [
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
        ])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();

        $statements = [];
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$statements): void {
            $statements[] = [$query->sql, $query->bindings];
        });

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id])->assertCreated();

        return $statements;
    }

    /**
     * @param  list<array{0: string, 1: array<int, mixed>}>  $statements
     */
    private function lockOf(array $statements, string $table): int|false
    {
        $table = preg_quote($table, '/');

        return collect($statements)->search(static fn (array $statement): bool => preg_match('/^select "id" from "'.$table.'" where "id" in \(.+\) order by "id" asc( for update)?$/', $statement[0]) === 1);
    }

    /**
     * @param  list<array{0: string, 1: array<int, mixed>}>  $statements
     */
    private function firstReservation(array $statements): int|false
    {
        return collect($statements)->search(static fn (array $statement): bool => str_starts_with($statement[0], 'insert into "'.shopper_table('inventory_histories').'"'));
    }

    private function stockedProduct(): Product
    {
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $product->mutateStock($this->inventory->id, 10);
        Price::query()->create(['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'amount' => 50000, 'currency_id' => $this->currency->id]);

        return $product;
    }
}
