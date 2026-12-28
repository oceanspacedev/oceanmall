<?php

declare(strict_types=1);

namespace App\Actions\Account;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Actions\Shipping\SyncOrderShippingFromShipments;
use App\Models\OrderShipment;
use App\Shipping\ParcelHandover;
use App\Support\OrderPaymentType;
use App\Support\OrderRefunds;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Events\Orders\OrderCompleted;
use Shopper\Core\Models\Order;

final readonly class ConfirmOrderReceived
{
    public function __construct(private SyncOrderShippingFromShipments $syncOrderShipping) {}

    public function handle(Order $order): Order
    {
        return DB::transaction(function () use ($order): Order {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            $shipments = OrderShipment::query()->where('order_id', $locked->id)->get();

            // Cancelled parcels and returned/failed parcels already superseded by a
            // reshipment never arrive; unreshipped returned/failed parcels must go
            // through RTS/reship first.
            $live = ParcelHandover::live($shipments);

            // Also when its parcel arrived after all: completed, it would no longer
            // owe the buyer the refund.
            if ($locked->status === OrderStatus::Cancelled || $locked->cancelled_at !== null) {
                throw ValidationException::withMessages([
                    'received' => __('This order was cancelled and cannot be confirmed as received.'),
                ]);
            }

            if ($locked->shipping_status === ShippingStatus::Delivered) {
                if (OrderRefunds::holdsMoney($locked) && $locked->status !== OrderStatus::Completed) {
                    self::refuseUncollected($live);
                    $locked->forceFill(['status' => OrderStatus::Completed])->save();
                    event(new OrderCompleted($locked));
                }

                return $locked;
            }

            $isPaid = OrderRefunds::holdsMoney($locked);

            if (! $isPaid && ! OrderPaymentType::isCod($locked)) {
                throw ValidationException::withMessages([
                    'received' => __('Payment must be completed before confirming delivery.'),
                ]);
            }

            if ($shipments->isEmpty()) {
                throw ValidationException::withMessages([
                    'received' => __('This order has no shipments to confirm.'),
                ]);
            }

            if (in_array($locked->shipping_status, [ShippingStatus::Returned, ShippingStatus::PartiallyReturned], true)
                && $live->count() === $shipments->reject(static fn (OrderShipment $s): bool => strtolower((string) $s->status) === NormalizeShipmentStatus::CANCELLED)->count()) {
                throw ValidationException::withMessages([
                    'received' => __('Paket telah dikembalikan ke pengirim dan tidak dapat dikonfirmasi diterima.'),
                ]);
            }

            if ($live->contains(static fn (OrderShipment $s): bool => in_array(
                strtolower((string) $s->status),
                [NormalizeShipmentStatus::RETURNED, NormalizeShipmentStatus::DELIVERY_FAILED],
                true,
            ))) {
                throw ValidationException::withMessages([
                    'received' => __('Paket yang gagal kirim atau diretur tidak dapat dikonfirmasi diterima.'),
                ]);
            }

            // Shipped: it carries an airway bill (staff or the provider entered it).
            $shipped = static fn (OrderShipment $shipment): bool => (is_string($shipment->awb) && trim($shipment->awb) !== '')
                || (is_string($shipment->tracking_number) && trim($shipment->tracking_number) !== '');

            if ($live->isEmpty() || ! $live->contains($shipped)) {
                throw ValidationException::withMessages([
                    'received' => __('Shipments must have an airway bill before you can confirm receipt.'),
                ]);
            }

            // The order is received when EVERY parcel arrived: one that has not
            // even shipped yet (a second warehouse) cannot be confirmed with it.
            if (! $live->every($shipped)) {
                throw ValidationException::withMessages([
                    'received' => __('Some packages of this order have not been shipped yet. You can confirm receipt once all of them have arrived.'),
                ]);
            }

            self::refuseUncollected($live);

            foreach ($live as $shipment) {
                $shipment->forceFill(['status' => NormalizeShipmentStatus::DELIVERED])->save();

                // Its courier sent it back, or its provider cancelled it,
                // since it was read: the save kept that.
                if ($shipment->status !== NormalizeShipmentStatus::DELIVERED) {
                    throw ValidationException::withMessages([
                        'received' => __('Paket yang gagal kirim atau diretur tidak dapat dikonfirmasi diterima.'),
                    ]);
                }
            }

            // Every live parcel is delivered now: moves shipping_status to delivered,
            // and marks Completed only when payment is already Paid (unpaid COD waits for remittance).
            $locked = $this->syncOrderShipping->handle($locked->refresh());

            if ($isPaid && $locked->status !== OrderStatus::Completed) {
                $locked->forceFill(['status' => OrderStatus::Completed])->save();
                event(new OrderCompleted($locked));
            }

            return $locked;
        });
    }

    /**
     * Confirming completes the order and opens returns: not while a parcel is
     * still at the store waiting for its courier. An order can read delivered
     * before that: one item line shipped from two warehouses is delivered with
     * its first parcel.
     *
     * @param  Collection<int, OrderShipment>  $live
     */
    private static function refuseUncollected(Collection $live): void
    {
        if ($live->contains(ParcelHandover::awaitsPickup(...))) {
            throw ValidationException::withMessages([
                'received' => __('The courier has not picked up every package of this order yet. You can confirm receipt once they have arrived.'),
            ]);
        }
    }
}
