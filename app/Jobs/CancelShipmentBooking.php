<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Shipping\SyncOrderShippingFromShipments;
use App\Actions\Stock\NoteStockStillOut;
use App\Listeners\CancelShipmentsOnOrderCancelled;
use App\Models\OrderShipment;
use App\Shipping\Contracts\CancelsShipments;
use App\Shipping\ShipmentFulfillment;
use App\Shipping\ShippingCapabilities;
use App\Support\ProviderGate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Withdraw the provider booking of a cancelled order's parcel once more, for
 * CancelShipmentsOnOrderCancelled: ProviderGate refused the call in the web
 * request that cancelled the order (it limits no queue worker), or the parcel
 * was being booked at that moment. A try that finds it still being booked
 * waits for the next one; there are enough to outlast the booking
 * (ShipmentFulfillment::LOCK_SECONDS).
 */
final class CancelShipmentBooking implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private const int WAIT_SECONDS = 30;

    public int $tries = 25;

    public int $maxExceptions = 5;

    public int $backoff = 60;

    public function __construct(public readonly int $orderShipmentId)
    {
        $this->afterCommit();
    }

    public function handle(ShippingCapabilities $capabilities, SyncOrderShippingFromShipments $syncOrderShipping, NoteStockStillOut $noteStockStillOut): void
    {
        $shipment = OrderShipment::query()->with('order')->find($this->orderShipmentId);

        if ($shipment === null) {
            return;
        }

        $driver = $capabilities->forShipmentSupporting($shipment, CancelsShipments::class);

        try {
            if (! ShipmentFulfillment::withdraw($this->orderShipmentId, static fn (OrderShipment $booked) => $driver?->cancelShipment($booked))) {
                $this->release(self::WAIT_SECONDS);

                return;
            }
        } catch (Throwable $e) {
            $noteStockStillOut->handle((int) $shipment->order_id);

            throw $e;
        }

        if ($shipment->order !== null) {
            $syncOrderShipping->handle($shipment->order);
        }

        $noteStockStillOut->handle((int) $shipment->order_id);
    }
}
