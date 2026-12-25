<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Livewire\Shopper\Dashboard\OperationalAlerts;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Zone;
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

    public function test_a_bank_transfer_without_an_account_number_is_named(): void
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create()->assignRole(config('shopper.admin.roles.admin'));
        $method = static fn (string $title, array $attributes): PaymentMethod => PaymentMethod::query()->create(['title' => $title, 'slug' => Str::slug($title), 'is_enabled' => true, 'driver' => 'manual', ...$attributes]);
        $zone = Zone::factory()->create(['is_enabled' => true]);
        $zone->paymentMethods()->attach([
            $method('Transfer Bank Manual', ['metadata' => json_encode(['payment_type' => 'bank_transfer'])])->id,
            $method('Bayar di tempat', ['metadata' => json_encode(['payment_type' => 'cod'])])->id,
        ]);
        $method('Transfer Bank Lain', ['metadata' => json_encode(['payment_type' => 'bank_transfer'])]);

        Livewire::actingAs($admin)->test(OperationalAlerts::class)
            ->assertSee('Pembeli tidak tahu harus transfer ke mana')
            ->assertSee('Transfer Bank Manual')
            ->assertDontSee('Bayar di tempat')
            ->assertDontSee('Transfer Bank Lain');

        PaymentMethod::query()->where('title', 'Transfer Bank Manual')->update(['instructions' => 'BCA 123 a.n. Toko']);
        Livewire::actingAs($admin)->test(OperationalAlerts::class)->assertDontSee('Pembeli tidak tahu harus transfer ke mana');
    }
}
