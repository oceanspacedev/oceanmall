<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The customer list and the customer's order tab say the same as the order
 * list: every order the customer placed, at what the buyer was charged.
 */
final class CustomerOrderFiguresTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.user'), 'guard_name' => 'web']);
        $this->sellInRupiah();
        $this->admin = User::factory()->create();
        $this->admin->assignRole(config('shopper.admin.roles.admin'));
        $this->customer = User::factory()->create();
        $this->customer->assignRole(config('shopper.admin.roles.user'));
    }

    public function test_the_customer_list_counts_every_order_the_customer_placed(): void
    {
        foreach ([OrderStatus::Cancelled, OrderStatus::Cancelled, OrderStatus::Cancelled, OrderStatus::New] as $status) {
            $this->order($status, PaymentStatus::Pending);
        }
        $this->order(OrderStatus::Completed, PaymentStatus::Paid);
        $other = User::factory()->create();
        $other->assignRole(config('shopper.admin.roles.user'));
        Order::factory()->create(['customer_id' => $other->id]);

        Livewire::actingAs($this->admin)
            ->test(config('shopper.components.customer.pages.customer-index'))
            ->assertTableColumnStateSet('orders_count', 5, $this->customer)
            ->assertTableColumnStateSet('orders_count', 1, $other);
    }

    public function test_the_customer_order_tab_shows_the_total_with_freight_like_the_order_list(): void
    {
        $order = $this->order(OrderStatus::New, PaymentStatus::Pending, charged: 168_000);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'quantity' => 1,
            'unit_price_amount' => 159_000,
        ]);
        $charged = shopper_money_format(168_000, 'IDR');

        Livewire::actingAs($this->admin)
            ->test('shopper-customers.orders', ['customer' => $this->customer])
            ->assertTableColumnStateSet('total', $charged, $order);

        Livewire::actingAs($this->admin)
            ->test(config('shopper.components.order.pages.order-index'))
            ->assertTableColumnStateSet('total', $charged, $order);
    }

    private function order(OrderStatus $status, PaymentStatus $payment, int $charged = 50_000): Order
    {
        return Order::factory()->create([
            'customer_id' => $this->customer->id,
            'status' => $status,
            'payment_status' => $payment,
            'currency_code' => 'IDR',
            'price_amount' => $charged,
        ]);
    }
}
