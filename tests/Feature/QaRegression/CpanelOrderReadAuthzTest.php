<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Livewire\Shopper\Dashboard\RecentOrders;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CpanelOrderReadAuthzTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_without_order_permissions_cannot_view_staff_invoice_or_recent_orders(): void
    {
        $this->configureShopperCpanel();

        $adminRole = Role::query()->firstOrCreate(['name' => 'administrator', 'guard_name' => 'web']);
        $managerRole = Role::query()->firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);

        foreach (['access_dashboard', 'browse_orders', 'read_orders'] as $perm) {
            Permission::query()->firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }
        $adminRole->givePermissionTo(['access_dashboard', 'browse_orders', 'read_orders']);

        $admin = User::factory()->create(['email' => 'inv-admin@example.com']);
        $admin->assignRole($adminRole);

        $bareManager = User::factory()->create(['email' => 'inv-bare-mgr@example.com']);
        $bareManager->assignRole($managerRole);

        $orderStaff = User::factory()->create(['email' => 'inv-order-staff@example.com']);
        $orderStaff->givePermissionTo(['access_dashboard', 'read_orders']);

        $customer = User::factory()->create(['first_name' => 'Rahasia', 'last_name' => 'Pembeli']);
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'number' => 'ORD-L3-AUTHZ-001',
            'currency_code' => 'IDR',
            'price_amount' => 250000,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ]);

        // Bare manager (0 permissions) must NOT view customer invoices or recent orders.
        $this->actingAs($bareManager)
            ->get(route('cpanel.orders.invoice', $order))
            ->assertRedirect(route('shopper.forbidden'));

        $this->actingAs($bareManager)
            ->get(route('shopper.dashboard'))
            ->assertOk()
            ->assertDontSee('ORD-L3-AUTHZ-001')
            ->assertDontSee('Rahasia Pembeli');

        Livewire::actingAs($bareManager)
            ->test(RecentOrders::class)
            ->assertForbidden();

        // Staff who may list orders but not read them are refused the invoice,
        // as they are the order page (Order\Detail::mount needs read_orders).
        $browseOnly = User::factory()->create(['email' => 'inv-browse-only@example.com']);
        $browseOnly->givePermissionTo(['access_dashboard', 'browse_orders']);

        $this->actingAs($browseOnly)
            ->get(route('shopper.orders.detail', $order))
            ->assertRedirect(route('shopper.forbidden'));

        $this->actingAs($browseOnly)
            ->get(route('cpanel.orders.invoice', $order))
            ->assertRedirect(route('shopper.forbidden'));

        // Staff with read_orders and admin can view both.
        $this->actingAs($orderStaff)
            ->get(route('cpanel.orders.invoice', $order))
            ->assertOk()
            ->assertSee('ORD-L3-AUTHZ-001');

        Livewire::actingAs($orderStaff)
            ->test(RecentOrders::class)
            ->assertOk()
            ->assertSee('ORD-L3-AUTHZ-001');

        $this->actingAs($admin)
            ->get(route('cpanel.orders.invoice', $order))
            ->assertOk();
    }
}
