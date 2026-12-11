<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The staff invoice shows the customer's name, address and items: it needs the
 * same order permission as the order page, not only a staff role (D-L5-3).
 */
final class StaffInvoicePermissionTest extends TestCase
{
    use RefreshDatabase;

    private function order(): Order
    {
        $this->configureShopperCpanel();

        return Order::factory()->create([
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ]);
    }

    private function staff(string $role, array $permissions = []): User
    {
        Role::query()->firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->givePermissionTo($permissions);

        return $user;
    }

    public function test_a_manager_without_an_order_permission_cannot_open_the_staff_invoice(): void
    {
        $order = $this->order();

        $this->actingAs($this->staff(config('shopper.admin.roles.manager')))
            ->get(route('cpanel.orders.invoice', $order))
            ->assertRedirect(route('shopper.forbidden'));
    }

    public function test_staff_who_may_read_orders_and_administrators_open_it(): void
    {
        $order = $this->order();

        $this->actingAs($this->staff(config('shopper.admin.roles.manager'), ['read_orders']))
            ->get(route('cpanel.orders.invoice', $order))
            ->assertOk()
            ->assertSee($order->number);

        $this->actingAs($this->staff(config('shopper.admin.roles.admin')))
            ->get(route('cpanel.orders.invoice', $order))
            ->assertOk();
    }
}
