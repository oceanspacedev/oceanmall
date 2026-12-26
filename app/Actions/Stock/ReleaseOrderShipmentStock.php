<?php

declare(strict_types=1);

namespace App\Actions\Stock;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Models\OrderShipment;
use App\Shipping\ParcelHandover;
use App\Shipping\ReservedUnits;
use App\Shipping\ShipmentMetadata;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Shopper\Core\Models\Order;

final class ReleaseOrderShipmentStock
{
    /**
     * Gives reserved units back to the warehouses they were reserved in
     * (ReservedUnits::heldBy()), once (either for the
     * whole order or for the shipments named, in split-warehouse orders). A
     * shipment named is released even when cancelled: its provider withdrew it
     * (ReturnWithdrawnParcelStock). One cancelled while its courier had it
     * gives nothing back: staff add its units once the parcel is in the store.
     *
     * @param  iterable<int, OrderShipment>|null  $onlyShipments
     * @return list<int> the shipments whose lines went back now
     */
    public function handle(Order $order, ?iterable $onlyShipments = null): array
    {
        $metadata = self::metadata($order);

        if (self::releasedWholeOrder($metadata)) {
            return [];
        }

        $releasedIds = self::releasedShipmentIds($metadata);

        $allShipments = OrderShipment::query()
            ->where('order_id', $order->id)
            ->with('lines')
            ->get();

        $activeShipments = $allShipments->reject(
            static fn (OrderShipment $shipment): bool => strtolower(trim((string) $shipment->status)) === NormalizeShipmentStatus::CANCELLED
                || ShipmentMetadata::isSupersededByReship($shipment, $allShipments),
        )->values();

        $held = ReservedUnits::heldBy($allShipments);
        $effectiveAllShipments = $allShipments->reject(
            static fn (OrderShipment $shipment): bool => self::isSupersededInOrder($shipment, $allShipments)
                || ($shipment->lines->isNotEmpty() && ! isset($held[(int) $shipment->id])),
        )->values();
        $withCourier = $effectiveAllShipments->filter(ParcelHandover::cancelledAfterPickup(...));

        if ($onlyShipments === null) {
            // When active shipments exist, cancelled/superseded historical shipments were
            // superseded and must never double-release or release stock held
            // by an already-shipped (AWB-bearing) active shipment.
            $targets = $activeShipments->isNotEmpty()
                ? $activeShipments->reject(
                    static fn (OrderShipment $shipment): bool => trim((string) ($shipment->awb ?: $shipment->tracking_number)) !== '',
                )->values()
                : $effectiveAllShipments->reject(ParcelHandover::cancelledAfterPickup(...))->values();
        } else {
            $onlyIds = collect($onlyShipments)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            $targets = $effectiveAllShipments->whereIn('id', $onlyIds)->values();
        }

        if ($targets->isEmpty() && ($activeShipments->isNotEmpty() || $withCourier->isNotEmpty())) {
            return [];
        }

        $releasedNow = [];

        foreach ($targets as $shipment) {
            if (in_array((int) $shipment->id, $releasedIds, true)) {
                continue;
            }

            foreach ($held[(int) $shipment->id] ?? [] as $inventoryId => $products) {
                foreach ($products as $product => $units) {
                    $this->release($inventoryId, $product, $units, $order);
                }
            }

            $releasedIds[] = $releasedNow[] = (int) $shipment->id;
        }

        // Merge into the existing metadata (address snapshot, payment refs):
        // Shopper's Order does not cast it, so it is stored as JSON text.
        $metadata['released_shipment_ids'] = array_values(array_unique($releasedIds));

        // Whole order only once every parcel that holds stock is back: a
        // cancelled parcel released before does not stand in for a live one.
        $expectedScope = $activeShipments->isNotEmpty() ? $activeShipments->concat($withCourier) : $effectiveAllShipments;
        if (($onlyShipments === null && $targets->count() === $expectedScope->count())
            || $expectedScope->every(static fn (OrderShipment $shipment): bool => in_array((int) $shipment->id, $metadata['released_shipment_ids'], true))) {
            $metadata['stock_released_at'] = now()->toIso8601String();
        }

        $order->forceFill(['metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)])->save();

        return $releasedNow;
    }

    /** Whether a parcel's lines already went back to its warehouse. */
    public static function released(Order $order, OrderShipment $shipment): bool
    {
        $metadata = self::metadata($order);

        return self::releasedWholeOrder($metadata) || in_array((int) $shipment->id, self::releasedShipmentIds($metadata), true);
    }

    /**
     * When every shipment on an order is already cancelled, exclude origins whose
     * same-order replacement exists in $allShipments so stock is released once on
     * the replacement rather than double-released across origin + replacement.
     * A replacement whose origin was reshipped again holds nothing either: the
     * later replacement took its units over.
     *
     * @param  Collection<int, OrderShipment>  $allShipments
     */
    private static function isSupersededInOrder(OrderShipment $shipment, Collection $allShipments): bool
    {
        if (ShipmentMetadata::isSupersededByReship($shipment, $allShipments)) {
            return true;
        }

        $replacementId = data_get($shipment->metadata, ShipmentMetadata::RESHIPPED_TO_SHIPMENT_ID);

        if (is_numeric($replacementId)
            && (int) $replacementId !== (int) $shipment->id
            && $allShipments->contains(static fn (OrderShipment $candidate): bool => (int) $candidate->id === (int) $replacementId)) {
            return true;
        }

        $origin = $allShipments->firstWhere('id', (int) data_get($shipment->metadata, ShipmentMetadata::RESHIP_OF_SHIPMENT_ID));
        $originReplacementId = data_get($origin?->metadata, ShipmentMetadata::RESHIPPED_TO_SHIPMENT_ID);

        return is_numeric($originReplacementId) && (int) $originReplacementId !== (int) $shipment->id;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private static function releasedWholeOrder(array $metadata): bool
    {
        // Legacy rows recorded the release under metadata.komerce.
        $released = data_get($metadata, 'stock_released_at')
            ?? data_get($metadata, 'komerce.stock_released_at');

        return is_string($released) && $released !== '';
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return list<int>
     */
    private static function releasedShipmentIds(array $metadata): array
    {
        return array_map('intval', array_values((array) ($metadata['released_shipment_ids'] ?? [])));
    }

    /**
     * @return array<string, mixed>
     */
    private static function metadata(Order $order): array
    {
        $metadata = $order->getAttribute('metadata');

        if (is_string($metadata) && trim($metadata) !== '') {
            $metadata = json_decode($metadata, true);
        }

        return is_array($metadata) ? $metadata : [];
    }

    /** @param  string  $product  "type:id" */
    private function release(int $inventoryId, string $product, int $units, Order $order): void
    {
        [$type, $id] = explode(':', $product);
        $class = Relation::getMorphedModel($type) ?? $type;

        if ($inventoryId <= 0 || ! class_exists($class)) {
            return;
        }

        /** @var Model|null $purchasable */
        $purchasable = $class::query()->find((int) $id);

        if ($purchasable === null || ! method_exists($purchasable, 'mutateStock')) {
            return;
        }

        $purchasable->mutateStock(
            $inventoryId,
            $units,
            0,
            'payment_expired',
            'Release stock after unpaid order expired or was cancelled',
            null,
            $order,
        );
    }
}
