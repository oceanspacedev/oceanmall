<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Models\OrderShipment;
use App\Models\User;
use App\Support\OrderPaymentType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Tests\TestCase;

/**
 * Staff refund part of a paid order (an item out of stock, freight charged
 * too high) and ship the rest. The order could not be labeled anymore, left
 * every open tab of the buyer's order list, and its buyer could not confirm
 * receipt.
 */
final class PartlyRefundedOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_rest_of_a_partly_refunded_order_ships_and_is_received(): void
    {
        $buyer = User::factory()->create();
        $order = Order::factory()->create([
            'number' => 'ORD-PART-1',
            'customer_id' => $buyer->id,
            'currency_code' => 'IDR',
            'price_amount' => 100000,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::PartiallyRefunded,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'payment_method_id' => PaymentMethod::factory()->create(['driver' => 'manual', 'slug' => 'transfer'])->id,
        ]);

        $this->assertTrue(OrderPaymentType::canFulfill($order));

        $this->actingAs($buyer)->get(route('account.orders', ['tab' => 'processing']))
            ->assertInertia(fn (Assert $page): Assert => $page->has('orders.data', 1));
        Sanctum::actingAs($buyer);
        $this->getJson('/api/v1/orders?tab=processing')->assertOk()->assertJsonCount(1, 'data')->assertJsonFragment(['processing' => 1]);

        OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => Inventory::factory()->create()->id,
            'status' => 'in_transit',
            'awb' => 'AWB-PART-1',
            'cost' => 9000,
        ]);
        $this->actingAs($buyer)->post(route('account.orders.confirm-received', $order))->assertSessionHasNoErrors();

        $this->assertSame(OrderStatus::Completed, $order->refresh()->status);
        $this->assertSame(PaymentStatus::PartiallyRefunded, $order->payment_status);
    }

    public function test_a_fully_refunded_order_never_ships(): void
    {
        $order = Order::factory()->create(['status' => OrderStatus::Processing, 'payment_status' => PaymentStatus::Refunded]);

        $this->assertFalse(OrderPaymentType::canFulfill($order));
    }
}
