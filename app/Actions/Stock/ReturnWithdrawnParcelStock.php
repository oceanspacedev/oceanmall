<?php

declare(strict_types=1);

namespace App\Actions\Stock;

use App\Models\OrderNote;
use App\Models\OrderShipment;
use App\Shipping\ParcelHandover;
use App\Shipping\ReservedUnits;
use App\Shipping\ShipmentMetadata;
use App\Support\OrderRefunds;
use Illuminate\Support\Facades\DB;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;

/**
 * The one way a cancelled order's units go back: a parcel cancelled before a
 * courier collected it (ParcelHandover::withdrawnBeforePickup()) gives the
 * units it holds back to the warehouses they were reserved in. The cancel
 * closes the parcels no courier and no provider has, which marks them so
 * (CancelOrderWithProviders), and leaves a provider booking to its driver;
 * the driver, its queued retry (CancelShipmentBooking), a webhook or the
 * tracking sync then marks the parcel cancelled, and OrderShipmentObserver
 * runs this for every one of them. A parcel withdrawn while its order stays
 * open keeps its units for the order until the order is cancelled.
 * ReleaseOrderShipmentStock's markers keep the release to once per parcel,
 * and ReservedUnits says which parcel holds which units.
 */
final readonly class ReturnWithdrawnParcelStock
{
    public function __construct(
        private ReleaseOrderShipmentStock $releaseStock,
        private ParcelHandover $handover,
    ) {}

    public function handle(int $shipmentId): void
    {
        DB::transaction(function () use ($shipmentId): void {
            $orderId = OrderShipment::query()->whereKey($shipmentId)->value('order_id');

            // The order row first, then the stock history rows (global lock order).
            $order = $orderId === null ? null : Order::query()->with('items')->lockForUpdate()->find($orderId);

            if (! $order instanceof Order || ! OrderRefunds::wasCancelled($order)) {
                return;
            }

            $this->forCancelledOrder($order);
        });
    }

    /**
     * Every parcel of the cancelled order whose row the caller holds that
     * was withdrawn before pickup, whatever its other parcels do. Staff read
     * where the units of a provider's booking went; a parcel the cancel
     * closed itself goes back without a note.
     */
    public function forCancelledOrder(Order $order): void
    {
        $parcels = OrderShipment::query()->with('lines')->where('order_id', $order->id)->get();
        $withdrawn = $parcels->filter(fn (OrderShipment $parcel): bool => ParcelHandover::withdrawnBeforePickup($parcel)
            && $this->handover->stayedInStore($order, $parcel, $parcels));

        if ($withdrawn->isEmpty()) {
            return;
        }

        $held = ReservedUnits::heldBy($parcels);
        $released = $this->releaseStock->handle($order, $withdrawn);

        foreach ($withdrawn->whereIn('id', $released) as $parcel) {
            if (ShipmentMetadata::externalReference($parcel) === null) {
                continue;
            }

            OrderNote::query()->create([
                'order_id' => $order->id,
                'type' => OrderNote::TYPE_AUDIT,
                'body' => sprintf(
                    'Stok paket resi %s kembali ke %s: penyedia pengiriman membatalkan paketnya.',
                    self::resi($parcel),
                    Inventory::query()->whereKey(array_keys($held[(int) $parcel->id] ?? []))->orderBy('id')->pluck('name')->join(', ', ' dan ') ?: 'gudangnya',
                ),
                'metadata' => ['order_shipment_id' => (int) $parcel->id],
            ]);
        }
    }

    /** How staff find the parcel: its resi, else the provider's order number. */
    public static function resi(OrderShipment $parcel): string
    {
        $resi = trim((string) ($parcel->awb ?: $parcel->tracking_number ?: $parcel->external_reference));

        return $resi !== '' ? $resi : '#'.$parcel->id;
    }
}
