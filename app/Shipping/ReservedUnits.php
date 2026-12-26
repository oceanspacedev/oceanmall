<?php

declare(strict_types=1);

namespace App\Shipping;

use App\Models\OrderShipment;
use Illuminate\Support\Collection;

/**
 * Which parcel stands for which of an order's reserved units. The order
 * reserves its stock once, for its first parcels. A reship, and a parcel staff
 * ship by hand once every parcel was cancelled (MirrorManualShopperShipping),
 * reserve nothing: they take over the units of the parcels before them, so a
 * unit is counted, and given back, through one parcel only.
 */
final class ReservedUnits
{
    /**
     * @param  Collection<int, OrderShipment>  $parcels  every parcel of one order, with its lines
     * @return array<int, array<string, int>> parcel id => "type:id" => units; nothing for a parcel that holds none
     */
    public static function heldBy(Collection $parcels): array
    {
        $held = [];

        foreach ($parcels->sortBy('id') as $parcel) {
            $units = [];

            foreach ($parcel->lines as $line) {
                $product = $line->purchasable_type.':'.$line->purchasable_id;
                $units[$product] = ($units[$product] ?? 0) + max(0, (int) $line->qty);
            }

            $origin = data_get($parcel->metadata, ShipmentMetadata::RESHIP_OF_SHIPMENT_ID);

            if (is_numeric($origin)) {
                // The failed parcel, and any earlier reship of it.
                $replaced = $parcels->filter(static fn (OrderShipment $earlier): bool => $earlier->id < $parcel->id
                    && ((int) $earlier->id === (int) $origin
                        || (int) data_get($earlier->metadata, ShipmentMetadata::RESHIP_OF_SHIPMENT_ID) === (int) $origin));
                $held = array_diff_key($held, array_flip($replaced->modelKeys()));
            } elseif (data_get($parcel->metadata, ShipmentMetadata::RECOVERED_FROM_ORDER_SHIPPING_ID) !== null) {
                $held = self::without($held, $units);
            }

            $held[(int) $parcel->id] = $units;
        }

        return array_filter(array_map(array_filter(...), $held));
    }

    /**
     * @param  array<int, array<string, int>>  $held
     * @param  array<string, int>  $taken
     * @return array<int, array<string, int>>
     */
    private static function without(array $held, array $taken): array
    {
        foreach ($held as $id => $products) {
            foreach ($products as $product => $units) {
                $moved = min($units, $taken[$product] ?? 0);
                $held[$id][$product] -= $moved;
                $taken[$product] = ($taken[$product] ?? 0) - $moved;
            }
        }

        return $held;
    }
}
