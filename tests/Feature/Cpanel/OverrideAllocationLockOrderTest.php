<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\Warehouse\OverrideAllocation;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderAddress;
use Tests\TestCase;

/**
 * A staff allocation move holds the stock rows of every line it moves in
 * the store's one stock lock order (App\Support\StockLock: products by id,
 * then variants by id), before it reads or writes any stock, whatever order
 * the moves come in. Place order holds them in the same order, so the two
 * wait for each other at the first row instead of each holding a row the
 * other needs (StaffMoveDuringOrderPostgresTest replays it on PostgreSQL).
 *
 * Before, the move locked each line's product as it reached it: staff held
 * the second product while an order held the first (40P01).
 */
final class OverrideAllocationLockOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_move_holds_its_products_then_its_variants_by_id_before_it_reads_stock(): void
    {
        $from = Inventory::factory()->create(['is_default' => true]);
        $to = Inventory::factory()->create(['is_default' => false]);
        [$first, $second] = [Product::factory()->standard()->create(), Product::factory()->standard()->create()];
        $parent = Product::factory()->standard()->create();
        $variant = ProductVariant::query()->create(['product_id' => $parent->id, 'name' => 'Hitam', 'sku' => 'PH-BLK']);

        foreach ([$first, $second, $variant] as $purchasable) {
            $purchasable->mutateStock($from->id, 5);
            $purchasable->mutateStock($to->id, 5);
        }

        $actor = User::factory()->create();
        $order = Order::factory()->create([
            'customer_id' => $actor->id,
            'shipping_address_id' => OrderAddress::query()->create([
                'customer_id' => $actor->id, 'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
                'postal_code' => '10110', 'city' => 'Jakarta', 'state' => 'DKI Jakarta', 'phone' => '081234567890', 'country_name' => 'Indonesia',
            ])->id,
            'price_amount' => 165000,
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Pending,
        ]);
        $shipment = OrderShipment::query()->create([
            'order_id' => $order->id, 'inventory_id' => $from->id, 'carrier_code' => 'jne', 'carrier_name' => 'JNE',
            'service_code' => 'REG', 'service_name' => 'Reguler', 'cost' => 15000, 'currency_code' => 'IDR', 'status' => 'pending',
        ]);

        // Moved in this order: the variant, then the higher product id.
        $moves = [];
        foreach ([$variant, $second, $first] as $purchasable) {
            $line = $shipment->lines()->create(['purchasable_type' => $purchasable->getMorphClass(), 'purchasable_id' => $purchasable->id, 'qty' => 1]);
            $moves[] = [
                'shipment_line_id' => $line->id, 'purchasable_type' => $purchasable->getMorphClass(), 'purchasable_id' => $purchasable->id,
                'qty' => 1, 'from_inventory_id' => $from->id, 'to_inventory_id' => $to->id,
            ];
        }

        $this->app->instance(FetchDeliveryRates::class, new class
        {
            /** @return list<array<string, mixed>> */
            public function handle(): array
            {
                return [['carrier_code' => 'jne', 'carrier_name' => 'JNE', 'service_code' => 'REG', 'service_name' => 'REG', 'amount' => 15000, 'currency' => 'IDR']];
            }
        });

        $statements = [];
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$statements): void {
            $statements[] = [$query->sql, $query->bindings];
        });

        resolve(OverrideAllocation::class)->handle($order, $moves, $actor);

        $products = $this->lockOf($statements, shopper_table('products'));
        $variants = $this->lockOf($statements, shopper_table('product_variants'));
        // A stock read sums quantities; reading which components the order took for a bundle (its recipe) is none.
        $stockRead = collect($statements)->search(static fn (array $statement): bool => str_contains($statement[0], 'from "'.shopper_table('inventory_histories').'"')
            && (stripos($statement[0], 'sum(') !== false || str_starts_with($statement[0], 'select "quantity"')));

        $this->assertIsInt($products, 'The move held its products in one statement.');
        $this->assertIsInt($variants, 'The move held its variants in one statement.');
        $this->assertSame([$first->id, $second->id], array_map(intval(...), $statements[$products][1]), 'The products are held lowest id first.');
        $this->assertSame([$variant->id], array_map(intval(...), $statements[$variants][1]));
        $this->assertLessThan($variants, $products, 'The products are held before the variants.');
        $this->assertLessThan($stockRead, $variants, 'Every row is held before the move reads any stock.');
        $this->assertSame(4, $first->fresh()->stockInventory($to->id), 'The move still moved the stock.');
        $this->assertSame(4, $variant->fresh()->stockInventory($to->id));
    }

    /**
     * @param  list<array{0: string, 1: array<int, mixed>}>  $statements
     */
    private function lockOf(array $statements, string $table): int|false
    {
        $table = preg_quote($table, '/');

        return collect($statements)->search(static fn (array $statement): bool => preg_match('/^select "id" from "'.$table.'" where "id" in \(.+\) order by "id" asc( for update)?$/', $statement[0]) === 1);
    }
}
