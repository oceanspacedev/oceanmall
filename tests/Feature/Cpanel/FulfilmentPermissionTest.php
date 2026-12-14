<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Livewire\Shopper\Pages\OrderShipments;
use App\Livewire\Shopper\SlideOvers\CreateShippingLabel;
use App\Livewire\Shopper\SlideOvers\ShipmentAddEvent;
use App\Models\User;
use Database\Seeders\GranularPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShipmentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\OrderShipping;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * A-CP-05: orders.fulfill is "Memproses pesanan, menerbitkan resi, &
 * memperbarui pelacakan gudang". The AWB form and manual tracking events
 * asked for edit_orders instead: the warehouse role got 403 while a CS role
 * without the fulfilment permission booked couriers.
 */
final class FulfilmentPermissionTest extends TestCase
{
    use RefreshDatabase;

    private User $warehouse;

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        (new GranularPermissionsSeeder)->run();
        foreach (['access_dashboard', 'browse_orders', 'read_orders', 'edit_orders'] as $name) {
            Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->warehouse = User::factory()->create();
        $this->warehouse->givePermissionTo(['access_dashboard', 'browse_orders', 'read_orders', 'orders.fulfill']);
        $this->clerk = User::factory()->create();
        $this->clerk->givePermissionTo(['access_dashboard', 'browse_orders', 'read_orders', 'edit_orders']);
    }

    public function test_awb_form_needs_the_fulfilment_permission(): void
    {
        $order = $this->paidOrder();

        Livewire::actingAs($this->warehouse)->test(CreateShippingLabel::class, ['order' => $order])->assertOk();
        Livewire::actingAs($this->clerk)->test(CreateShippingLabel::class, ['order' => $order])->assertForbidden();
    }

    public function test_warehouse_role_saves_a_manual_awb(): void
    {
        $order = $this->paidOrder();
        $item = OrderItem::query()->create([
            'order_id' => $order->id,
            'name' => 'Kemeja',
            'sku' => 'KMJ-01',
            'product_type' => 'product',
            'product_id' => 1,
            'quantity' => 1,
            'unit_price_amount' => 100000,
        ]);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'kurir-toko', 'is_enabled' => true]);

        Livewire::actingAs($this->warehouse)
            ->test(CreateShippingLabel::class, ['order' => $order])
            ->set('data.carrier_id', $carrier->id)
            ->set('data.tracking_number', 'RESI-GUDANG-1')
            ->set('data.items', [['item_id' => $item->id]])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue(OrderShipping::query()->where('order_id', $order->id)
            ->where('tracking_number', 'RESI-GUDANG-1')->exists());
    }

    public function test_manual_tracking_events_need_the_fulfilment_permission(): void
    {
        $shipping = OrderShipping::factory()->create([
            'order_id' => $this->paidOrder()->id,
            'tracking_number' => 'RESI-MANUAL-1',
            'status' => ShipmentStatus::Pending,
        ]);

        Livewire::actingAs($this->clerk)
            ->test(ShipmentAddEvent::class, ['shipment' => $shipping])
            ->set('data.status', ShipmentStatus::PickedUp->value)
            ->set('data.occurred_at', now()->toDateTimeString())
            ->call('save')
            ->assertNotified(__('shopper::notifications.unauthorized.title'));
        $this->assertSame(ShipmentStatus::Pending, $shipping->fresh()->status);

        Livewire::actingAs($this->warehouse)
            ->test(ShipmentAddEvent::class, ['shipment' => $shipping])
            ->set('data.status', ShipmentStatus::PickedUp->value)
            ->set('data.occurred_at', now()->toDateTimeString())
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(ShipmentStatus::PickedUp, $shipping->fresh()->status);
    }

    public function test_shipments_page_refresh_tracking_needs_the_fulfilment_permission(): void
    {
        $refresh = static fn ($action): bool => $action->isAuthorized();

        Livewire::actingAs($this->warehouse)->test(OrderShipments::class)
            ->assertTableActionExists('refreshProviderTracking', $refresh);
        Livewire::actingAs($this->clerk)->test(OrderShipments::class)
            ->assertTableActionExists('refreshProviderTracking', static fn ($action): bool => ! $action->isAuthorized());
    }

    private function paidOrder(): Order
    {
        return Order::factory()->create([
            'number' => 'ORD-FUL-'.uniqid(),
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'price_amount' => 150000,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ]);
    }
}
