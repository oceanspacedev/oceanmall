<?php

declare(strict_types=1);

namespace App\Observers;

use App\Actions\Shipping\DispatchShipmentFulfillment;
use App\Actions\Stock\ReturnWithdrawnParcelStock;
use App\Models\OrderShipment;
use App\Shipping\ParcelHandover;
use App\Support\OrderPaymentType;
use Illuminate\Support\Facades\DB;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;

/**
 * A shipment created for an already-paid order (allocation override, lazy
 * EnsureOrderShipments) is handed to its provider straight away. Not one of a
 * partly refunded order: what was refunded may be in it, so staff book it.
 *
 * A parcel cancelled before any courier collected it may give its units back
 * (ReturnWithdrawnParcelStock): every driver, retry, webhook and tracking sync
 * that cancels a parcel saves it here.
 */
final class OrderShipmentObserver
{
    public function created(OrderShipment $shipment): void
    {
        if (app()->runningUnitTests() || $shipment->awb || $shipment->tracking_number) {
            return;
        }

        $order = $shipment->order;
        if (! $order instanceof Order
            || ! self::booksItself($order)) {
            return;
        }

        $shipmentId = (int) $shipment->id;

        DB::afterCommit(static function () use ($shipmentId): void {
            $fresh = OrderShipment::query()->with('order')->find($shipmentId);
            if (! $fresh instanceof OrderShipment || $fresh->awb || $fresh->tracking_number) {
                return;
            }

            $freshOrder = $fresh->order;
            if (! $freshOrder instanceof Order
                || ! self::booksItself($freshOrder)) {
                return;
            }

            $dispatcher = resolve(DispatchShipmentFulfillment::class);

            if ($dispatcher->needsFulfillment($fresh)) {
                $dispatcher->dispatchOne($shipmentId);
            }
        });
    }

    public function updated(OrderShipment $shipment): void
    {
        if (! ParcelHandover::withdrawnBeforePickup($shipment) || ! $shipment->wasChanged('status')) {
            return;
        }

        $shipmentId = (int) $shipment->id;

        // In its own transaction, which takes the order row first, once
        // whatever saved the parcel has committed.
        DB::afterCommit(static fn () => resolve(ReturnWithdrawnParcelStock::class)->handle($shipmentId));
    }

    private static function booksItself(Order $order): bool
    {
        return OrderPaymentType::canFulfill($order) && $order->payment_status !== PaymentStatus::PartiallyRefunded;
    }
}
