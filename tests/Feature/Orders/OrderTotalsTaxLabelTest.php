<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Models\OrderShipment;
use App\Models\Product;
use App\Support\OrderTotals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Tests\TestCase;

/**
 * Whether an order's PPN sat inside its prices is what checkout recorded
 * from the tax zone (metadata.checkout_totals.tax_inclusive). The order
 * page ("Pajak (termasuk PPN)"), the API breakdown and the order mail
 * ("PPN (sudah termasuk)") read it from OrderTotals.
 *
 * Before, OrderTotals guessed it from the sums: goods minus discount plus
 * freight equal to the total meant "included". An order recorded with PPN
 * on top whose total held no PPN (a pipeline that totalled before it taxed)
 * was told the PPN was already in the price. Only orders placed before
 * checkout recorded it are still read from the sums.
 */
final class OrderTotalsTaxLabelTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return iterable<string, array{0: array<string, mixed>|null, 1: int, 2: bool}>
     */
    public static function orders(): iterable
    {
        // recorded checkout totals, total charged, PPN included
        yield 'recorded on top, the sums coincide' => [['shipping' => 15000, 'tax_inclusive' => false], 65000, false];
        yield 'recorded on top, PPN added' => [['shipping' => 15000, 'tax_inclusive' => false], 70500, false];
        yield 'recorded included' => [['shipping' => 15000, 'tax_inclusive' => true], 65000, true];
        yield 'not recorded, the sums say included' => [null, 65000, true];
        yield 'not recorded, the sums say on top' => [null, 70500, false];
    }

    /**
     * @param  array<string, mixed>|null  $recorded
     */
    #[DataProvider('orders')]
    public function test_the_ppn_label_follows_what_checkout_recorded(?array $recorded, int $total, bool $inclusive): void
    {
        $product = Product::factory()->standard()->create();
        $order = Order::factory()->create([
            'price_amount' => $total,
            'tax_amount' => 5500,
            'currency_code' => 'IDR',
            'metadata' => $recorded === null ? null : json_encode(['checkout_totals' => $recorded]),
        ]);
        $order->items()->create([
            'name' => 'Lampu', 'sku' => 'LMP', 'quantity' => 1, 'unit_price_amount' => 50000,
            'product_type' => $product->getMorphClass(), 'product_id' => $product->id,
        ]);
        OrderShipment::query()->create(['order_id' => $order->id, 'inventory_id' => Inventory::factory()->create()->id, 'cost' => 15000, 'currency_code' => 'IDR', 'status' => 'pending']);

        $totals = OrderTotals::of($order->load('items'), OrderShipment::query()->where('order_id', $order->id)->get());

        $this->assertSame(5500, $totals['tax']);
        $this->assertSame($inclusive, $totals['tax_inclusive']);
    }
}
