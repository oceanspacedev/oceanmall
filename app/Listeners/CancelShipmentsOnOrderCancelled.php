<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Actions\Shipping\SyncOrderShippingFromShipments;
use App\Actions\Stock\NoteStockStillOut;
use App\Jobs\CancelShipmentBooking;
use App\Models\OrderShipment;
use App\Shipping\Contracts\CancelsShipments;
use App\Shipping\ShipmentFulfillment;
use App\Shipping\ShippingCapabilities;
use App\Support\ProviderBusy;
use Shopper\Core\Events\Orders\OrderCancelled;
use Shopper\Core\Models\Order;
use Throwable;

/**
 * A cancelled order cancels the provider orders behind its warehouse
 * shipments, each through the configured driver that can (CancelsShipments).
 * Drivers make this idempotent; manual shipments have nothing to cancel. A
 * parcel being booked right now is left to the queue, which withdraws the
 * booking once it is over.
 * The order's shipping status is then derived again from its shipments, so a
 * booked parcel that is cancelled no longer reads as shipped. A withdrawn
 * parcel's units go back when it is saved cancelled (OrderShipmentObserver);
 * staff read about every other one in an order note (NoteStockStillOut).
 */
final readonly class CancelShipmentsOnOrderCancelled
{
    public function __construct(
        private ShippingCapabilities $capabilities,
        private SyncOrderShippingFromShipments $syncOrderShipping,
        private NoteStockStillOut $noteStockStillOut,
    ) {}

    public function handle(OrderCancelled $event): void
    {
        $order = $event->order instanceof Order
            ? $event->order
            : Order::query()->find($event->order->id);

        if (! $order instanceof Order) {
            return;
        }

        $shipments = OrderShipment::query()->where('order_id', $order->id)->get();

        foreach ($shipments as $shipment) {
            $driver = $this->capabilities->forShipmentSupporting($shipment, CancelsShipments::class);

            if ($driver !== null) {
                $shipment->closeUnbooked();
            }

            try {
                if (! ShipmentFulfillment::withdraw((int) $shipment->id, static fn (OrderShipment $booked) => $driver?->cancelShipment($booked))) {
                    CancelShipmentBooking::dispatch((int) $shipment->id);
                }
            } catch (Throwable $e) {
                if (ProviderBusy::causedBy($e)) {
                    CancelShipmentBooking::dispatch((int) $shipment->id);
                }

                report($e);
            }
        }

        if ($shipments->isNotEmpty()) {
            $this->syncOrderShipping->handle($order);
            $this->noteStockStillOut->handle((int) $order->id);
        }
    }
}
