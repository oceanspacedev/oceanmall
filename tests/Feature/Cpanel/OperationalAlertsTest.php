<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Livewire\Shopper\Dashboard\OperationalAlerts;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Tests\TestCase;

final class OperationalAlertsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_paid_order_still_unshipped_a_day_later_is_flagged_on_the_dashboard(): void
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create()->assignRole(config('shopper.admin.roles.admin'));

        $this->paidOrder(ShippingStatus::Unfulfilled, paidHoursAgo: 30);
        $this->paidOrder(ShippingStatus::Unfulfilled, paidHoursAgo: 2);
        $this->paidOrder(ShippingStatus::Shipped, paidHoursAgo: 30);

        Livewire::actingAs($admin)
            ->test(OperationalAlerts::class)
            ->assertViewHas('overdueShipments', 1)
            ->assertSee('Terlambat');
    }

    private function paidOrder(ShippingStatus $shipping, int $paidHoursAgo): Order
    {
        return Order::factory()->create([
            'number' => 'ORD-ALERT-'.uniqid(),
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => $shipping,
            'paid_at' => now()->subHours($paidHoursAgo),
        ]);
    }
}
