<?php

declare(strict_types=1);

namespace Tests\Feature\Account;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Models\OrderShipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Tests\TestCase;

final class ConfirmOrderReceivedTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Order, 2: OrderShipment}
     */
    private function paidOrderWithLabeledShipment(): array
    {
        $customer = User::factory()->create();
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Shipped,
            'currency_code' => 'IDR',
        ]);
        $inventory = Inventory::factory()->create();
        $shipment = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $inventory->id,
            'carrier_code' => 'jne',
            'carrier_name' => 'JNE',
            'service_code' => 'REG',
            'service_name' => 'Regular',
            'cost' => 18000,
            'currency_code' => 'IDR',
            'status' => NormalizeShipmentStatus::IN_TRANSIT,
            'awb' => 'JNE123',
            'tracking_number' => 'JNE123',
        ]);

        return [$customer, $order, $shipment];
    }

    public function test_customer_can_confirm_order_received(): void
    {
        [$customer, $order, $shipment] = $this->paidOrderWithLabeledShipment();

        $this->actingAs($customer)
            ->from(route('account.orders.show', $order))
            ->post(route('account.orders.confirm-received', $order))
            ->assertRedirect(route('account.orders.show', $order));

        $order->refresh();
        $shipment->refresh();

        $this->assertSame(NormalizeShipmentStatus::DELIVERED, $shipment->status);
        $this->assertSame(ShippingStatus::Delivered, $order->shipping_status);
        $this->assertSame(OrderStatus::Completed, $order->status);
    }

    public function test_confirm_received_is_idempotent_when_already_completed(): void
    {
        [$customer, $order] = $this->paidOrderWithLabeledShipment();
        $order->forceFill([
            'status' => OrderStatus::Completed,
            'shipping_status' => ShippingStatus::Delivered,
        ])->save();

        $this->actingAs($customer)
            ->post(route('account.orders.confirm-received', $order))
            ->assertRedirect();

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
    }

    public function test_confirm_received_requires_payment_and_awb(): void
    {
        [$customer, $order, $shipment] = $this->paidOrderWithLabeledShipment();
        $order->forceFill(['payment_status' => PaymentStatus::Pending])->save();

        $this->actingAs($customer)
            ->from(route('account.orders.show', $order))
            ->post(route('account.orders.confirm-received', $order))
            ->assertSessionHasErrors('received');

        $shipment->forceFill(['awb' => null, 'tracking_number' => null])->save();
        $order->forceFill(['payment_status' => PaymentStatus::Paid])->save();

        $this->actingAs($customer)
            ->from(route('account.orders.show', $order))
            ->post(route('account.orders.confirm-received', $order))
            ->assertSessionHasErrors('received');
    }

    /**
     * A provider hands out the resi when the parcel is booked. Completing the
     * order on it opened returns for goods still at the store.
     */
    public function test_a_booked_parcel_cannot_be_confirmed_before_its_courier_collects_it(): void
    {
        $this->withoutVite();
        [$customer, $order, $shipment] = $this->paidOrderWithLabeledShipment();
        OrderShipment::query()->whereKey($shipment->id)->update(['status' => NormalizeShipmentStatus::LABELED, 'external_reference' => 'BOOKING-1']);
        Sanctum::actingAs($customer);

        $this->actingAs($customer)
            ->get(route('account.orders.show', $order))
            ->assertInertia(fn (Assert $page) => $page->where('shipments.0.awaiting_pickup', true));
        $this->getJson('/api/v1/orders/'.$order->number)
            ->assertJsonPath('data.shipments.0.awaiting_pickup', true);

        $this->actingAs($customer)
            ->from(route('account.orders.show', $order))
            ->post(route('account.orders.confirm-received', $order))
            ->assertSessionHasErrors('received');
        $this->postJson("/api/v1/orders/{$order->number}/confirm-received")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Kurir belum menjemput semua paket pesanan ini. Konfirmasi terima bisa dilakukan setelah paket sampai.');

        $this->assertSame(NormalizeShipmentStatus::LABELED, $shipment->fresh()->status);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);

        $shipment->forceFill(['status' => NormalizeShipmentStatus::PICKED_UP])->save();

        $this->getJson('/api/v1/orders/'.$order->number)
            ->assertJsonPath('data.shipments.0.awaiting_pickup', false);
        $this->postJson("/api/v1/orders/{$order->number}/confirm-received")
            ->assertOk()
            ->assertJsonPath('data.status', OrderStatus::Completed->value);
    }

    public function test_one_booked_parcel_still_at_the_store_holds_the_whole_order(): void
    {
        [$customer, $order, $travelling] = $this->paidOrderWithLabeledShipment();
        $waiting = $travelling->replicate()->forceFill([
            'status' => NormalizeShipmentStatus::LABELED,
            'awb' => 'JNE124',
            'tracking_number' => 'JNE124',
            'external_reference' => 'BOOKING-2',
        ]);
        $waiting->save();

        $this->actingAs($customer)
            ->from(route('account.orders.show', $order))
            ->post(route('account.orders.confirm-received', $order))
            ->assertSessionHasErrors('received');

        $this->assertSame(NormalizeShipmentStatus::IN_TRANSIT, $travelling->fresh()->status);
        $this->assertSame(NormalizeShipmentStatus::LABELED, $waiting->fresh()->status);

        // A cancelled booking never arrives, so nothing waits for it.
        $waiting->forceFill(['status' => NormalizeShipmentStatus::CANCELLED])->save();

        $this->actingAs($customer)
            ->post(route('account.orders.confirm-received', $order))
            ->assertSessionHasNoErrors();
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
    }

    /** One item line shipped from two warehouses reads delivered with its first parcel. */
    public function test_an_order_that_reads_delivered_still_waits_for_a_booked_parcel(): void
    {
        [$customer, $order, $shipment] = $this->paidOrderWithLabeledShipment();
        OrderShipment::query()->whereKey($shipment->id)->update(['status' => NormalizeShipmentStatus::LABELED, 'external_reference' => 'BOOKING-3']);
        $order->forceFill(['shipping_status' => ShippingStatus::Delivered])->save();

        $this->actingAs($customer)
            ->from(route('account.orders.show', $order))
            ->post(route('account.orders.confirm-received', $order))
            ->assertSessionHasErrors('received');

        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
    }

    /** The store's own courier never scans: staff typing the resi is the last news of the parcel. */
    public function test_a_parcel_whose_resi_staff_typed_can_be_confirmed_without_a_scan(): void
    {
        $this->withoutVite();
        [$customer, $order, $shipment] = $this->paidOrderWithLabeledShipment();
        OrderShipment::query()->whereKey($shipment->id)->update(['status' => NormalizeShipmentStatus::LABELED, 'driver' => 'manual']);

        $this->actingAs($customer)
            ->get(route('account.orders.show', $order))
            ->assertInertia(fn (Assert $page) => $page->where('shipments.0.awaiting_pickup', false));
        $this->actingAs($customer)
            ->post(route('account.orders.confirm-received', $order))
            ->assertSessionHasNoErrors();

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
    }

    /** Its courier's scan, or its provider's cancel, is stored while the buyer's request runs. */
    #[TestWith([NormalizeShipmentStatus::RETURNED])]
    #[TestWith([NormalizeShipmentStatus::CANCELLED])]
    public function test_a_parcel_that_went_back_meanwhile_is_not_received(string $scanned): void
    {
        [$customer, $order, $shipment] = $this->paidOrderWithLabeledShipment();
        $stored = false;
        OrderShipment::retrieved(static function (OrderShipment $read) use (&$stored, $shipment, $scanned): void {
            if (! $stored && $read->is($shipment)) {
                $stored = true;
                OrderShipment::query()->whereKey($shipment->id)->toBase()->update(['status' => $scanned]);
            }
        });

        $this->actingAs($customer)
            ->post(route('account.orders.confirm-received', $order))
            ->assertSessionHasErrors('received');

        $this->assertTrue($stored);
        $this->assertNotSame(NormalizeShipmentStatus::DELIVERED, $shipment->fresh()->status);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
    }

    public function test_non_owner_cannot_confirm_received(): void
    {
        [, $order] = $this->paidOrderWithLabeledShipment();
        $intruder = User::factory()->create();

        $this->actingAs($intruder)
            ->post(route('account.orders.confirm-received', $order))
            ->assertNotFound();
    }
}
