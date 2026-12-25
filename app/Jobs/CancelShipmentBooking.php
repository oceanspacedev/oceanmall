<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Shipping\SyncOrderShippingFromShipments;
use App\Listeners\CancelShipmentsOnOrderCancelled;
use App\Models\OrderShipment;
use App\Shipping\Contracts\CancelsShipments;
use App\Shipping\ShippingCapabilities;
use App\Support\ProviderGate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Withdraw the provider booking of a cancelled order's parcel once more, for
 * CancelShipmentsOnOrderCancelled: ProviderGate refused the call in the web
 * request that cancelled the order, and it limits no queue worker.
 */
final class CancelShipmentBooking implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    public int $backoff = 60;

    public function __construct(public readonly int $orderShipmentId)
    {
        $this->afterCommit();
    }

    public function handle(ShippingCapabilities $capabilities, SyncOrderShippingFromShipments $syncOrderShipping): void
    {
        $shipment = OrderShipment::query()->with('order')->find($this->orderShipmentId);
        $driver = $shipment === null ? null : $capabilities->forShipmentSupporting($shipment, CancelsShipments::class);

        if ($shipment === null || $driver === null) {
            return;
        }

        $driver->cancelShipment($shipment);

        if ($shipment->order !== null) {
            $syncOrderShipping->handle($shipment->order);
        }
    }
}
