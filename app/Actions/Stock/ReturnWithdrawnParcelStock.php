<?php

declare(strict_types=1);

namespace App\Actions\Stock;

use App\Models\OrderNote;
use App\Models\OrderShipment;
use App\Shipping\ParcelHandover;
use App\Shipping\ReservedUnits;
use App\Support\OrderRefunds;
use Illuminate\Support\Facades\DB;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;

/**
 * Puts the units of a cancelled order's parcel back in the parcel's own
 * warehouse once its provider withdrew the booking before a courier came.
 * The cancel leaves a booked resi to its driver (ParcelHandover::releasable());
 * the driver, its queued retry (CancelShipmentBooking), a webhook or the
 * tracking sync then marks the parcel cancelled, and OrderShipmentObserver
 * runs this for every one of them. A parcel withdrawn while its order stays
 * open keeps its units for the order until the order is cancelled: the
 * cancel then gives them back (CancelOrderWithProviders). ReleaseOrderShipmentStock's
 * markers keep the release to once, and give nothing back for a reship whose
 * units a later reship of the same parcel took over.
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
     * was withdrawn before pickup, whatever its other parcels do.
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
