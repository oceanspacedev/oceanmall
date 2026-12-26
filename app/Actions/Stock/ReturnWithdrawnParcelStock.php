<?php

declare(strict_types=1);

namespace App\Actions\Stock;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Models\OrderNote;
use App\Models\OrderShipment;
use App\Shipping\ParcelHandover;
use App\Support\OrderRefunds;
use Illuminate\Support\Facades\DB;
use Shopper\Core\Models\Order;

/**
 * Puts the units of a cancelled order's parcel back in the parcel's own
 * warehouse once its provider withdrew the booking before a courier came.
 * The cancel leaves a booked resi to its driver (ParcelHandover::releasable());
 * the driver, its queued retry (CancelShipmentBooking), a webhook or the
 * tracking sync then marks the parcel cancelled, and OrderShipmentObserver
 * runs this for every one of them. A parcel withdrawn while its order stays
 * open keeps its units for the order. ReleaseOrderShipmentStock's markers
 * keep the release to once.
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

            $parcels = OrderShipment::query()->with(['lines', 'inventory'])->where('order_id', $order->id)->get();
            $parcel = $parcels->firstWhere('id', $shipmentId);

            if (! $parcel instanceof OrderShipment
                || strtolower(trim((string) $parcel->status)) !== NormalizeShipmentStatus::CANCELLED
                || ! $this->handover->stayedInStore($order, $parcel, $parcels)
                || $this->releaseStock->handle($order, [$parcel]) === []) {
                return;
            }

            OrderNote::query()->create([
                'order_id' => $order->id,
                'type' => OrderNote::TYPE_AUDIT,
                'body' => sprintf(
                    'Stok paket resi %s kembali ke %s: penyedia pengiriman membatalkan paketnya.',
                    self::resi($parcel),
                    $parcel->inventory?->name ?? 'gudangnya',
                ),
                'metadata' => ['order_shipment_id' => (int) $parcel->id],
            ]);
        });
    }

    /** How staff find the parcel: its resi, else the provider's order number. */
    public static function resi(OrderShipment $parcel): string
    {
        $resi = trim((string) ($parcel->awb ?: $parcel->tracking_number ?: $parcel->external_reference));

        return $resi !== '' ? $resi : '#'.$parcel->id;
    }
}
