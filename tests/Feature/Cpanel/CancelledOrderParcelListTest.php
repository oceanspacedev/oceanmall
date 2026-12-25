<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Livewire\Shopper\Pages\OrderShipments;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\ShipmentStatus;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderShipping;
use Tests\TestCase;

final class CancelledOrderParcelListTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_parcel_of_a_cancelled_order_is_not_listed_as_on_its_way(): void
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create()->assignRole(config('shopper.admin.roles.admin'));
        $moving = $this->parcel(OrderStatus::Processing);
        $cancelled = $this->parcel(OrderStatus::Cancelled);

        $list = Livewire::actingAs($admin)->test(OrderShipments::class);

        $list->set('activeTab', 'in_transit')->assertCanSeeTableRecords([$moving])->assertCanNotSeeTableRecords([$cancelled]);
        $list->set('activeTab', 'cancelled')->assertCanSeeTableRecords([$cancelled])->assertCanNotSeeTableRecords([$moving])
            ->assertTableColumnFormattedStateSet('status', 'Dibatalkan', $cancelled);
        $list->set('activeTab', 'all')->assertTableColumnFormattedStateSet('status', ShipmentStatus::InTransit->getLabel(), $moving);
    }

    private function parcel(OrderStatus $status): OrderShipping
    {
        $order = Order::factory()->create(['number' => 'ORD-LIST-'.uniqid(), 'currency_code' => 'IDR', 'status' => $status]);

        return OrderShipping::query()->create([
            'order_id' => $order->id,
            'carrier_id' => Carrier::factory()->create()->id,
            'status' => ShipmentStatus::InTransit,
            'tracking_number' => 'JNE'.$order->id,
            'shipped_at' => now(),
        ]);
    }
}
