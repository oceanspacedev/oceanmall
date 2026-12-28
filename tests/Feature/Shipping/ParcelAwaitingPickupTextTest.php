<?php

declare(strict_types=1);

namespace Tests\Feature\Shipping;

use App\Actions\Notify\NotifyOrderCustomer;
use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Actions\Shipping\SyncOrderShippingFromShipments;
use App\Enums\OrderNotificationType;
use App\Models\OrderShipment;
use App\Models\User;
use App\Notifications\OrderStatusNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Tests\TestCase;

/**
 * A provider hands out the resi at booking, and the order counts as shipped
 * from then on. The buyer read "dikirim" while the parcel was still at the
 * store: until the courier collects it, it waits for its courier.
 */
final class ParcelAwaitingPickupTextTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buyer = User::factory()->create();
        Sanctum::actingAs($this->buyer);
    }

    public function test_a_booked_parcel_waits_for_its_courier_and_a_collected_one_is_on_its_way(): void
    {
        $order = $this->shipped();
        $parcel = $this->parcel($order, NormalizeShipmentStatus::LABELED, booked: true);

        $this->assertAwaiting(true, $order);
        $this->assertSame(['Resi pesanan sudah terbit', "Pesanan {$order->number} sudah dikemas dan menunggu dijemput kurir."], $this->notice($order, OrderNotificationType::Shipped));

        $parcel->update(['status' => NormalizeShipmentStatus::PICKED_UP]);
        $this->assertAwaiting(false, $order);
    }

    public function test_one_collected_parcel_or_a_resi_staff_typed_in_is_on_its_way(): void
    {
        $split = $this->shipped();
        $this->parcel($split, NormalizeShipmentStatus::LABELED, booked: true);
        $this->parcel($split, NormalizeShipmentStatus::IN_TRANSIT, booked: true);
        $this->assertAwaiting(false, $split);

        $manual = $this->shipped();
        $this->parcel($manual, NormalizeShipmentStatus::LABELED, booked: false);
        $this->assertAwaiting(false, $manual);
        $this->assertSame(['Pesanan dikirim', "Pesanan {$manual->number} sedang dalam pengiriman."], $this->notice($manual, OrderNotificationType::Shipped));
    }

    public function test_a_split_order_has_not_left_while_its_other_parcel_is_not_booked(): void
    {
        $split = $this->shipped();
        $this->parcel($split, NormalizeShipmentStatus::LABELED, booked: true);
        $this->parcel($split, NormalizeShipmentStatus::PENDING, booked: false)->update(['awb' => null]);

        $this->assertAwaiting(true, $split);
    }

    public function test_the_buyer_is_told_once_when_the_courier_collects_a_booked_parcel(): void
    {
        $order = $this->shipped();
        $order->forceFill(['shipping_status' => ShippingStatus::Unfulfilled])->save();
        $parcel = $this->parcel($order, NormalizeShipmentStatus::LABELED, booked: true);
        $sync = function () use ($order): array {
            resolve(SyncOrderShippingFromShipments::class)->handle($order->refresh());
            $this->travel(2)->minutes();

            return $this->buyer->notifications()->reorder('created_at')->get()->pluck('data.title')->all();
        };

        $this->assertSame(['Resi pesanan sudah terbit'], $sync());
        $this->assertSame(['Resi pesanan sudah terbit'], $sync());

        $parcel->update(['status' => NormalizeShipmentStatus::PICKED_UP]);
        $this->assertSame(['Resi pesanan sudah terbit', 'Pesanan dikirim'], $sync());

        $parcel->update(['status' => NormalizeShipmentStatus::IN_TRANSIT]);
        $this->assertSame(['Resi pesanan sudah terbit', 'Pesanan dikirim'], $sync());
        $this->assertSame(
            ["Resi pesanan sudah terbit — {$order->number}", "Pesanan dikirim — {$order->number}"],
            resolve('mailer')->getSymfonyTransport()->messages()->map(static fn ($sent): string => $sent->getOriginalMessage()->getSubject())->all(),
        );
    }

    public function test_two_syncs_at_once_tell_it_once(): void
    {
        $order = $this->shipped();
        $order->forceFill(['shipping_status' => ShippingStatus::Unfulfilled])->save();
        $this->parcel($order, NormalizeShipmentStatus::PICKED_UP, booked: true);
        $overlapped = false;
        // The tracking refresh of another worker, between this one's look at
        // what was sent and its own notice.
        Event::listen(NotificationSending::class, static function (NotificationSending $event) use (&$overlapped, $order): void {
            if (! $overlapped && $event->notification instanceof OrderStatusNotification) {
                $overlapped = true;
                resolve(SyncOrderShippingFromShipments::class)->handle(Order::query()->findOrFail($order->id));
            }
        });

        resolve(SyncOrderShippingFromShipments::class)->handle($order->refresh());

        $this->assertTrue($overlapped);
        $this->assertSame(['Pesanan dikirim'], $this->buyer->notifications()->get()->pluck('data.title')->all());
    }

    public function test_a_resi_booked_after_the_order_was_on_its_way_is_no_news(): void
    {
        $order = $this->shipped();
        $parcel = $this->parcel($order, NormalizeShipmentStatus::IN_TRANSIT, booked: true);
        $this->notice($order, OrderNotificationType::Shipped);

        OrderShipment::query()->whereKey($parcel->id)->update(['status' => NormalizeShipmentStatus::LABELED]);
        $this->notice($order, OrderNotificationType::Shipped);

        $this->assertSame(['Pesanan dikirim'], $this->buyer->notifications()->get()->pluck('data.title')->all());
    }

    public function test_an_order_that_arrived_and_is_completed_asks_for_no_confirmation(): void
    {
        $order = $this->shipped();
        $order->forceFill(['shipping_status' => ShippingStatus::Delivered, 'status' => OrderStatus::Completed])->save();
        $this->assertSame("Pesanan {$order->number} sudah sampai. Terima kasih sudah berbelanja.", $this->notice($order, OrderNotificationType::Delivered)[1]);

        $partly = $this->shipped();
        $partly->forceFill(['shipping_status' => ShippingStatus::PartiallyDelivered])->save();
        $this->assertStringEndsWith('Silakan konfirmasi jika sudah diterima.', $this->notice($partly, OrderNotificationType::Delivered)[1]);
    }

    public function test_the_courier_delivering_the_last_parcel_asks_for_no_confirmation(): void
    {
        $order = $this->shipped();
        $first = $this->parcel($order, NormalizeShipmentStatus::IN_TRANSIT, booked: true);
        $second = $this->parcel($order, NormalizeShipmentStatus::IN_TRANSIT, booked: true);
        $sync = function () use ($order): ?string {
            resolve(SyncOrderShippingFromShipments::class)->handle($order->refresh());

            return $this->buyer->notifications()->get()->pluck('data')->firstWhere('type', OrderNotificationType::Delivered->value)['body'] ?? null;
        };
        $this->assertNull($sync());

        $first->update(['status' => NormalizeShipmentStatus::DELIVERED]);
        $second->update(['status' => NormalizeShipmentStatus::DELIVERED]);

        $this->assertSame("Pesanan {$order->number} sudah sampai. Terima kasih sudah berbelanja.", $sync());
        $this->assertSame(OrderStatus::Completed, $order->refresh()->status);
    }

    private function assertAwaiting(bool $expected, Order $order): void
    {
        $this->getJson("/api/v1/orders/{$order->number}")->assertOk()->assertJsonPath('data.awaiting_pickup', $expected);
        $listed = collect($this->getJson('/api/v1/orders')->assertOk()->json('data'))->firstWhere('id', $order->id);
        $this->assertSame($expected, $listed['awaiting_pickup']);

        $this->actingAs($this->buyer, 'web');
        $this->get(route('account.orders.show', $order))->assertInertia(static fn ($page) => $page->where('awaitingPickup', $expected));
        $web = collect($this->get(route('account.orders'))->assertOk()->inertiaProps('orders.data'))->firstWhere('id', $order->id);
        $this->assertSame($expected, $web['awaiting_pickup']);
        $recent = collect($this->get(route('dashboard'))->assertOk()->inertiaProps('recentOrders'))->firstWhere('id', $order->id);
        $this->assertSame($expected, $recent['awaiting_pickup']);
    }

    /**
     * @return array{string, string} title and body
     */
    private function notice(Order $order, OrderNotificationType $type): array
    {
        resolve(NotifyOrderCustomer::class)->handle($order, $type);
        $data = $this->buyer->notifications()->get()->pluck('data')->firstWhere('order_id', $order->id);

        return [$data['title'], $data['body']];
    }

    private function shipped(): Order
    {
        return Order::factory()->create([
            'customer_id' => $this->buyer->id,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Shipped,
            'currency_code' => 'IDR',
        ]);
    }

    private function parcel(Order $order, string $status, bool $booked): OrderShipment
    {
        return OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => Inventory::factory()->create()->id,
            'carrier_code' => 'jne',
            'service_code' => 'REG',
            'cost' => 18000,
            'currency_code' => 'IDR',
            'status' => $status,
            'awb' => 'JNE'.fake()->unique()->numerify('#####'),
            'external_reference' => $booked ? 'KOM-'.fake()->unique()->numerify('####') : null,
        ]);
    }
}
