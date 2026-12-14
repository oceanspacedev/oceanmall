<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\Warehouse\OverrideAllocation;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderAddress;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Tests\PostgresRaceTestCase;
use Throwable;

/**
 * Staff move an order's lines to another warehouse while a buyer orders the
 * same goods, on PostgreSQL with two real sessions (PostgresRaceTestCase;
 * the buyer's order is cart-race-actor.php). Both hold stock rows in the
 * store's one stock lock order (App\Support\StockLock: products by id, then
 * variants by id), each in one go before touching stock, so the order waits
 * at its first row holding none and both are done.
 *
 * Before, the move locked each line's row as it reached it and the order
 * locked variants before products. Staff held the second product while the
 * order held the first, or staff held a product while the order held a
 * variant, and each then waited for the other (40P01, a 500 for one side).
 */
final class StaffMoveDuringOrderPostgresTest extends PostgresRaceTestCase
{
    private Currency $currency;

    private Inventory $from;

    private Inventory $to;

    private CarrierOption $option;

    private PaymentMethod $payment;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        // Checkout sells in IDR only (CheckoutCurrency): shopper_currency() is IDR.
        $this->sellInRupiah();
        $this->currency = Currency::query()->where('code', shopper_currency())->first()
            ?? Currency::factory()->create(['code' => shopper_currency(), 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $this->currency->id]);
        $zone->countries()->attach($country->id);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $this->option = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $this->payment = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->paymentMethods()->attach($this->payment->id);
        $this->from = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        $this->to = Inventory::factory()->create(['is_default' => false, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $this->currency->id]);
    }

    public function test_staff_moving_the_higher_product_first_and_an_order_of_both_products_are_both_done(): void
    {
        [$first, $second] = [$this->stocked(), $this->stocked()];
        $buyer = $this->buyerWith([['product_id' => $first->id], ['product_id' => $second->id]]);

        $this->assertBothDone($buyer, [$second, $first]);
    }

    public function test_staff_moving_a_product_then_a_variant_and_an_order_of_both_are_both_done(): void
    {
        $phone = $this->stocked();
        $black = $this->stocked(ProductVariant::query()->create(['product_id' => $phone->id, 'name' => 'Hitam', 'sku' => 'PH-BLK', 'weight_value' => 0.5, 'weight_unit' => 'kg']));
        $lamp = $this->stocked();
        $buyer = $this->buyerWith([['product_id' => $phone->id, 'variant_id' => $black->id], ['product_id' => $lamp->id]]);

        $this->assertBothDone($buyer, [$lamp, $black]);
    }

    /**
     * Staff move one unit of each of $moved, in that order, from the order's
     * warehouse to the other one; once the move locked its first product,
     * the buyer places the order.
     *
     * @param  list<Model>  $moved
     */
    private function assertBothDone(User $buyer, array $moved): void
    {
        [$staffOrder, $moves] = $this->staffOrderOf($moved);
        $this->app->instance(FetchDeliveryRates::class, new class
        {
            /** @return list<array<string, mixed>> */
            public function handle(): array
            {
                return [['carrier_code' => 'jne', 'carrier_name' => 'JNE', 'service_code' => 'REG', 'service_name' => 'REG', 'amount' => 15000, 'currency' => 'IDR']];
            }
        });

        $staff = $this->backendPid();
        $order = $this->actor(['place-order', (string) $buyer->id, (string) $this->payment->id]);
        $connection = DB::getDefaultConnection();
        $products = preg_quote(shopper_table('products'), '/');
        $paused = false;
        $waitedAt = null;

        DB::listen(function (QueryExecuted $query) use ($order, $staff, $connection, $products, &$paused, &$waitedAt): void {
            if ($paused || $query->connectionName !== $connection || DB::transactionLevel() < 1 || preg_match('/^select .* from "'.$products.'" .*for update$/', $query->sql) !== 1) {
                return;
            }

            $paused = true;
            $order->start();
            $waitedAt = $this->lockWaitOf($order, $staff);
        });

        $error = null;

        try {
            resolve(OverrideAllocation::class)->handle($staffOrder, $moves, User::factory()->create());
        } catch (Throwable $e) {
            $error = $e;
        }

        $order->wait();
        $placed = $this->lastJsonLine($order->getOutput());

        $this->assertTrue($paused, 'The staff move locked a product.');
        $this->assertNull($error, 'The staff move was aborted: '.($error?->getMessage() ?? ''));
        $this->assertSame(201, $placed['status'] ?? null, 'The order was aborted: '.$order->getOutput().$order->getErrorOutput());
        $this->assertMatchesRegularExpression(
            '/^select "id" from "'.$products.'" where "id" in \(.+\) order by "id" asc for update$/',
            (string) $waitedAt,
            'The order waits at its first product, holding no stock row. Order: '.$order->getOutput(),
        );

        $this->assertSame(1, Order::query()->where('customer_id', $buyer->id)->count());
        foreach ($moved as $purchasable) {
            $this->assertSame(9, $purchasable->fresh()->stockInventory($this->to->id), 'Staff moved one unit to the other warehouse.');
        }
    }

    /**
     * @param  list<Model>  $moved
     * @return array{0: Order, 1: list<array<string, mixed>>}
     */
    private function staffOrderOf(array $moved): array
    {
        $customer = User::factory()->create();
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'shipping_address_id' => OrderAddress::query()->create([
                'customer_id' => $customer->id, 'first_name' => 'Sari', 'last_name' => 'Dewi', 'street_address' => 'Jl. Sudirman 2',
                'postal_code' => '10110', 'city' => 'Jakarta', 'state' => 'DKI Jakarta', 'phone' => '081234567891', 'country_name' => 'Indonesia',
            ])->id,
            'price_amount' => 115000,
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Pending,
        ]);
        $shipment = OrderShipment::query()->create([
            'order_id' => $order->id, 'inventory_id' => $this->from->id, 'carrier_code' => 'jne', 'carrier_name' => 'JNE',
            'service_code' => 'REG', 'service_name' => 'Reguler', 'cost' => 15000, 'currency_code' => 'IDR', 'status' => 'pending',
        ]);

        $moves = array_map(function (Model $purchasable) use ($shipment): array {
            $line = $shipment->lines()->create(['purchasable_type' => $purchasable->getMorphClass(), 'purchasable_id' => $purchasable->getKey(), 'qty' => 1]);

            return [
                'shipment_line_id' => $line->id, 'purchasable_type' => $purchasable->getMorphClass(), 'purchasable_id' => $purchasable->getKey(),
                'qty' => 1, 'from_inventory_id' => $this->from->id, 'to_inventory_id' => $this->to->id,
            ];
        }, $moved);

        return [$order, $moves];
    }

    /**
     * A buyer whose app cart holds one unit of each line, with the store's
     * courier picked.
     *
     * @param  list<array<string, int>>  $lines
     */
    private function buyerWith(array $lines): User
    {
        Sanctum::actingAs($buyer = User::factory()->create());

        foreach ($lines as $line) {
            $this->postJson('/api/v1/cart/items', [...$line, 'quantity' => 1])->assertOk();
        }

        $this->postJson('/api/v1/checkout/shipping-address', [
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
        ])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();

        return $buyer;
    }

    /**
     * @template T of Model
     *
     * @param  T|null  $purchasable
     * @return T|Product
     */
    private function stocked(?Model $purchasable = null): Model
    {
        $purchasable ??= Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $purchasable->mutateStock($this->from->id, 10);
        $purchasable->mutateStock($this->to->id, 10);
        Price::query()->create(['priceable_type' => $purchasable->getMorphClass(), 'priceable_id' => $purchasable->getKey(), 'amount' => 50000, 'currency_id' => $this->currency->id]);

        return $purchasable;
    }
}
