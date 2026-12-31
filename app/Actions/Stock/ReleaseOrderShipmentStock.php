<?php

declare(strict_types=1);

namespace App\Actions\Stock;

use App\Models\OrderShipment;
use App\Shipping\ReservedUnits;
use App\Stock\StockMovements;
use App\Stock\StockRecipes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Shopper\Core\Models\Order;

final class ReleaseOrderShipmentStock
{
    private const string EVENT = 'payment_expired';

    private const string DESCRIPTION = 'Release stock after unpaid order expired or was cancelled';

    /**
     * Gives the units the parcels named hold back to the warehouses they were
     * reserved in (ReservedUnits::heldBy()), once per parcel. Callers name
     * only parcels whose goods are in the store: withdrawn before a courier
     * collected them (ReturnWithdrawnParcelStock). The order records each
     * parcel whose units went back, and once every parcel holding units is
     * back, the order as a whole (stock_released_at; older releases wrote
     * only that).
     *
     * @param  iterable<int, OrderShipment>  $parcels
     * @return list<int> the parcels whose units went back now
     */
    public function handle(Order $order, iterable $parcels): array
    {
        $metadata = self::metadata($order);

        if (self::releasedWholeOrder($metadata)) {
            return [];
        }

        $releasedIds = self::releasedShipmentIds($metadata);
        $held = ReservedUnits::heldBy(OrderShipment::query()->where('order_id', $order->id)->with('lines')->get());
        $releasedNow = [];

        foreach ($parcels as $parcel) {
            $id = (int) $parcel->id;

            if (! isset($held[$id]) || in_array($id, $releasedIds, true)) {
                continue;
            }

            foreach ($held[$id] as $inventoryId => $products) {
                foreach ($products as $product => $units) {
                    $this->release($inventoryId, $product, $units, $order);
                }
            }

            $releasedIds[] = $releasedNow[] = $id;
        }

        if ($releasedNow === []) {
            return [];
        }

        // Merge into the existing metadata (address snapshot, payment refs):
        // Shopper's Order does not cast it, so it is stored as JSON text.
        $metadata['released_shipment_ids'] = $releasedIds;

        if (array_diff(array_keys($held), $releasedIds) === []) {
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

        /** @var Model|null $purchasable also one deleted meanwhile, which staff may restore */
        $purchasable = $class::query()->withoutGlobalScope(SoftDeletingScope::class)->find((int) $id);

        if ($purchasable !== null && method_exists($purchasable, 'mutateStock')) {
            $purchasable->mutateStock($inventoryId, $units, 0, self::EVENT, self::DESCRIPTION, null, $order);

            return;
        }

        // A bundle deleted since (a variant is deleted for good): its
        // components still get back what the order took of them.
        $recipe = StockRecipes::ofOrder($order, $type, (int) $id);

        if ($recipe->bundle) {
            StockMovements::bundle($recipe, $units, $inventoryId, 0, self::EVENT, self::DESCRIPTION, null, $order);
        }
    }
}
