<?php

declare(strict_types=1);

namespace Tests\Feature\Account;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Tests\TestCase;

/**
 * The customer's order pages serialise the order model for Inertia: the store's
 * unit cost and settlement figures must not travel with it (D-L5-4).
 */
final class OrderPagePrivacyTest extends TestCase
{
    use RefreshDatabase;

    private const STAFF_ONLY = ['gateway_fee', 'net_settlement', 'actual_shipping_cost', 'cod_remitted_at', 'cod_remitted_by'];

    /** @return array{0: User, 1: Order} */
    private function paidOrder(): array
    {
        $customer = User::factory()->create();
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'currency_code' => 'IDR',
            'status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Delivered,
        ]);
        $order->forceFill(['gateway_fee' => 4000, 'net_settlement' => 96000, 'actual_shipping_cost' => 15000, 'cod_remitted_at' => now(), 'cod_remitted_by' => 1])->save();

        $product = Product::factory()->create();
        OrderItem::query()->create([
            'order_id' => $order->id,
            'name' => $product->name,
            'sku' => 'SKU-PRIVATE',
            'product_type' => $product->getMorphClass(),
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price_amount' => 100000,
            'unit_cost_amount' => 61234,
        ]);

        return [$customer, $order];
    }

    public function test_the_order_page_carries_no_cost_or_settlement_figures(): void
    {
        $this->withoutVite();
        [$customer, $order] = $this->paidOrder();

        $response = $this->actingAs($customer)->get(route('account.orders.show', $order))->assertOk();

        $response->assertInertia(fn (Assert $page) => $page
            ->component('account/order-show')
            ->where('order.items.0.unit_price_amount', 100000)
            ->missing('order.items.0.unit_cost_amount')
            ->missing('order.gateway_fee')
            ->missing('order.net_settlement')
            ->missing('order.actual_shipping_cost')
            ->missing('order.cod_remitted_at')
            ->missing('order.cod_remitted_by'));
        $this->assertStringNotContainsString('61234', (string) $response->getContent());
    }

    public function test_the_order_list_carries_no_cost_or_settlement_figures(): void
    {
        $this->withoutVite();
        [$customer] = $this->paidOrder();

        $response = $this->actingAs($customer)->get(route('account.orders', ['tab' => 'all']))->assertOk();

        $response->assertInertia(function (Assert $page): void {
            $order = $page->toArray()['props']['orders']['data'][0];

            foreach (self::STAFF_ONLY as $field) {
                $this->assertArrayNotHasKey($field, $order);
            }

            $this->assertArrayNotHasKey('unit_cost_amount', $order['items'][0]);
        });
        $this->assertStringNotContainsString('61234', (string) $response->getContent());
    }
}
