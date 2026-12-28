<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Models\OrderShipment;
use App\Shipping\ShippingCapabilities;

/** Who tracks the parcel shown: its events come from that provider only. */
trait FindsShipmentProvider
{
    private function providerName(): ?string
    {
        $tracking = trim((string) $this->shipment->tracking_number);
        $capabilities = resolve(ShippingCapabilities::class);

        $shipments = OrderShipment::query()
            ->where('order_id', $this->shipment->order_id)
            ->where(static function ($query): void {
                $query->whereNull('status')
                    ->orWhereRaw('lower(status) != ?', [NormalizeShipmentStatus::CANCELLED]);
            })
            ->when($tracking !== '', static fn ($query) => $query->where(
                static fn ($q) => $q->where('awb', $tracking)->orWhere('tracking_number', $tracking),
            ))
            ->get();

        foreach ($shipments as $orderShipment) {
            if (($driver = $capabilities->fulfillerFor($orderShipment)) !== null) {
                return $driver->name();
            }
        }

        return null;
    }
}
