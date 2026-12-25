<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Actions\Shipping\SyncOrderShippingFromShipments;
use App\Jobs\CancelShipmentBooking;
use App\Models\OrderShipment;
use App\Shipping\Contracts\CancelsShipments;
use App\Shipping\ShipmentMetadata;
use App\Shipping\ShippingCapabilities;
use App\Support\ProviderBusy;
use Shopper\Core\Events\Orders\OrderCancelled;
use Shopper\Core\Models\Order;
use Throwable;

/**
 * A cancelled order cancels the provider orders behind its warehouse
 * shipments, each through the configured driver that can (CancelsShipments).
 * Drivers make this idempotent; manual shipments have nothing to cancel.
 * The order's shipping status is then derived again from its shipments, so a
 * booked parcel that is cancelled no longer reads as shipped.
 */
final readonly class CancelShipmentsOnOrderCancelled
{
    public function __construct(
        private ShippingCapabilities $capabilities,
        private SyncOrderShippingFromShipments $syncOrderShipping,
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

            if ($driver === null) {
                continue;
            }

            $hasAwb = trim((string) ($shipment->awb ?: $shipment->tracking_number)) !== '';

            if (ShipmentMetadata::externalReference($shipment) === null && ! $hasAwb) {
                $status = strtolower(trim((string) $shipment->status));

                if (! in_array($status, [NormalizeShipmentStatus::CANCELLED, NormalizeShipmentStatus::DELIVERED], true)) {
                    $shipment->forceFill(['status' => NormalizeShipmentStatus::CANCELLED])->save();
                }

                continue;
            }

            try {
                $driver->cancelShipment($shipment);
            } catch (Throwable $e) {
                if (ProviderBusy::causedBy($e)) {
                    CancelShipmentBooking::dispatch((int) $shipment->id);
                }

                report($e);
            }
        }

        if ($shipments->isNotEmpty()) {
            $this->syncOrderShipping->handle($order);
        }
    }
}
