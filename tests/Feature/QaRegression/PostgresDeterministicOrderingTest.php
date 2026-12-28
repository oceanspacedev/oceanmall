<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Actions\Shipping\EnsureOrderShipments;
use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Actions\Shipping\SyncOrderShippingFromShipments;
use App\Actions\Warehouse\SuggestAllocation;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\FulfillmentStatus;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\OrderShipping;
use Tests\TestCase;

/**
 * PostgreSQL MVCC relocates updated rows in heap pages, so queries without an
 * explicit ORDER BY return updated rows last. Allocation and shipment sync must
 * order by primary key so shipment sequence and split-item bindings stay
 * deterministic on PostgreSQL.
 *
 * Both tests also run on SQLite and pin the same id order there. Without ORDER BY,
 * SQLite reads order shipments through the (order_id, inventory_id) index, so the
 * id order changed SQLite's outcome too, deliberately.
 */
final class PostgresDeterministicOrderingTest extends TestCase
{
    use RefreshDatabase;

    public function test_suggest_allocation_keeps_cart_line_order_after_first_line_is_updated(): void
    {
        $invA = Inventory::factory()->create(['is_default' => true]);
        $invB = Inventory::factory()->create(['is_default' => false]);

        $productA = Product::factory()->standard()->create(['is_visible' => true, 'published_at' => now()->subDay()]);
        $productA->mutateStock($invA->id, 10);

        $productB = Product::factory()->standard()->create(['is_visible' => true, 'published_at' => now()->subDay()]);
        $productB->mutateStock($invB->id, 10);

        $cart = Cart::query()->create(['currency_code' => 'IDR']);
        $lineA = $cart->lines()->create([
            'purchasable_type' => $productA->getMorphClass(),
            'purchasable_id' => $productA->id,
            'quantity' => 1,
            'unit_price_amount' => 100000,
        ]);
        $cart->lines()->create([
            'purchasable_type' => $productB->getMorphClass(),
            'purchasable_id' => $productB->id,
            'quantity' => 1,
            'unit_price_amount' => 50000,
        ]);

        // Updating an indexed column forces a non-HOT tuple write on PostgreSQL,
        // relocating row 1's physical ctid after row 2 so unordered SELECT returns row 2 first.
        $lineA->update(['purchasable_id' => $productB->id]);
        $lineA->update(['purchasable_id' => $productA->id]);

        $plan = resolve(SuggestAllocation::class)->handle($cart->fresh(), []);

        $this->assertSame(
            [$invA->id, $invB->id],
            array_map(static fn ($draft): int => $draft->inventory_id, $plan->shipments),
        );
    }

    public function test_sync_order_shipping_keeps_id_order_after_first_shipment_is_updated(): void
    {
        $customer = User::factory()->create();
        $invA = Inventory::factory()->create(['is_default' => true]);
        $invB = Inventory::factory()->create(['is_default' => false]);
        $product = Product::factory()->standard()->create(['is_visible' => true, 'published_at' => now()->subDay()]);

        $order = Order::factory()->create([
            'number' => 'ORD-PG-ORDER-1',
            'customer_id' => $customer->id,
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Shipped,
            'price_amount' => 200000,
        ]);

        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_type' => $product->getMorphClass(),
            'product_id' => $product->id,
            'quantity' => 2,
            'unit_price_amount' => 100000,
        ]);

        // Give shipment 1 the higher inventory_id so an Index Scan on (order_id, inventory_id)
        // AND a non-HOT status update both put shipment 2 before shipment 1 without ORDER BY id.
        $s1 = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $invB->id,
            'driver' => 'manual',
            'carrier_code' => 'jne',
            'service_code' => 'REG',
            'cost' => 12000,
            'currency_code' => 'IDR',
            'status' => NormalizeShipmentStatus::DELIVERED,
            'awb' => 'AWB-PG-1',
            'tracking_number' => 'AWB-PG-1',
        ]);
        $s1->lines()->create([
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'qty' => 1,
        ]);

        $s2 = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $invA->id,
            'driver' => 'manual',
            'carrier_code' => 'jne',
            'service_code' => 'REG',
            'cost' => 12000,
            'currency_code' => 'IDR',
            'status' => NormalizeShipmentStatus::RETURNED,
            'awb' => 'AWB-PG-2',
            'tracking_number' => 'AWB-PG-2',
        ]);
        $s2->lines()->create([
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'qty' => 1,
        ]);

        // Updating an indexed column (status) forces a non-HOT tuple write on PostgreSQL,
        // relocating shipment 1's physical ctid after shipment 2 so unordered SELECT returns shipment 2 first.
        OrderShipment::query()->whereKey($s1->id)->update(['status' => NormalizeShipmentStatus::IN_TRANSIT]);
        OrderShipment::query()->whereKey($s1->id)->update(['status' => NormalizeShipmentStatus::DELIVERED]);

        // Reset any binding created by model observers so SyncOrderShippingFromShipments binds from scratch.
        OrderItem::query()->where('order_id', $order->id)->update([
            'order_shipping_id' => null,
            'fulfillment_status' => FulfillmentStatus::Pending,
        ]);

        resolve(SyncOrderShippingFromShipments::class)->handle($order->fresh());

        // The unbound item goes to the first parcel by id, AWB-PG-1 (delivered), on
        // both databases. Before ORDER BY id, SQLite bound it to the returned parcel AWB-PG-2.
        $item = OrderItem::query()->where('order_id', $order->id)->sole();
        $this->assertSame('AWB-PG-1', OrderShipping::query()->find($item->order_shipping_id)?->tracking_number);
        $this->assertSame(FulfillmentStatus::Delivered, $item->fulfillment_status);

        $ensured = resolve(EnsureOrderShipments::class)->handle($order->fresh());
        $this->assertSame([$s1->id, $s2->id], $ensured->pluck('id')->all());
    }
}
