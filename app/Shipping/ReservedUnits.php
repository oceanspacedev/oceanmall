<?php

declare(strict_types=1);

namespace App\Shipping;

use App\Models\OrderShipment;
use Illuminate\Support\Collection;
use Shopper\Core\Models\Inventory;

/**
 * Which parcel stands for which of an order's reserved units, and in which
 * warehouse each unit was reserved. The order reserves its stock once, for
 * its first parcels, each in its own warehouse. A reship, and a parcel staff
 * ship by hand once every parcel was cancelled (MirrorManualShopperShipping),
 * reserve nothing: they take over units of the parcels before them, each in
 * the warehouse it was reserved in, so a unit is counted, and given back,
 * through one parcel only. A reship takes over the units of the parcel it
 * replaces, and holds next to them what staff moved into it since, reserved in
 * its own warehouse (OverrideAllocation); a parcel shipped by hand takes only
 * units still in the store, those of parcels withdrawn before a courier
 * collected them.
 */
final class ReservedUnits
{
    /**
     * @param  Collection<int, OrderShipment>  $parcels  every parcel of one order, with its lines
     * @return array<int, array<int, array<string, int>>> parcel id => warehouse id => "type:id" => units; nothing for a parcel that holds none
     */
    public static function heldBy(Collection $parcels): array
    {
        $held = [];

        foreach ($parcels->sortBy('id') as $parcel) {
            $lines = self::lines($parcel);
            $origin = data_get($parcel->metadata, ShipmentMetadata::RESHIP_OF_SHIPMENT_ID);

            if (is_numeric($origin)) {
                // The failed parcel, whose lines it was made with, and any earlier reship of it
                // whose units are in the store: a courier may still have those of another.
                $replaced = $parcels->filter(static fn (OrderShipment $earlier): bool => $earlier->id < $parcel->id
                    && ((int) $earlier->id === (int) $origin
                        || ((int) data_get($earlier->metadata, ShipmentMetadata::RESHIP_OF_SHIPMENT_ID) === (int) $origin
                            && ParcelHandover::withdrawnBeforePickup($earlier))));
                $madeWith = self::lines($parcels->firstWhere('id', (int) $origin));
                [$held, $units] = self::takeOver($held, $madeWith, $replaced->modelKeys());

                foreach ($lines as $product => $quantity) {
                    $movedIn = max(0, $quantity - ($madeWith[$product] ?? 0));
                    $units[(int) $parcel->inventory_id][$product] = ($units[(int) $parcel->inventory_id][$product] ?? 0) + $movedIn;
                }
            } elseif (data_get($parcel->metadata, ShipmentMetadata::RECOVERED_FROM_ORDER_SHIPPING_ID) !== null) {
                $inStore = $parcels->filter(ParcelHandover::withdrawnBeforePickup(...))->modelKeys();
                [$held, $units] = self::takeOver($held, $lines, $inStore);
            } else {
                $units = [(int) $parcel->inventory_id => $lines];
            }

            $held[(int) $parcel->id] = $units;
        }

        return array_filter(array_map(static fn (array $warehouses): array => array_filter(array_map(array_filter(...), $warehouses)), $held));
    }

    /**
     * @param  array<int, array<int, array<string, int>>>  $held
     * @param  array<string, int>  $wanted  "type:id" => units
     * @param  list<int>  $from  the parcels whose units may be taken
     * @return array{0: array<int, array<int, array<string, int>>>, 1: array<int, array<string, int>>}
     */
    private static function takeOver(array $held, array $wanted, array $from): array
    {
        $taken = [];

        foreach (array_intersect_key($held, array_flip($from)) as $id => $warehouses) {
            foreach ($warehouses as $warehouse => $products) {
                foreach ($products as $product => $units) {
                    $moved = min($units, $wanted[$product] ?? 0);

                    if ($moved > 0) {
                        $held[$id][$warehouse][$product] -= $moved;
                        $wanted[$product] -= $moved;
                        $taken[$warehouse][$product] = ($taken[$warehouse][$product] ?? 0) + $moved;
                    }
                }
            }
        }

        return [$held, $taken];
    }

    /**
     * The warehouses heldBy() names for a parcel, as staff read them.
     *
     * @param  array<int, array<string, int>>  $units
     */
    public static function warehouses(array $units): string
    {
        return Inventory::query()->whereKey(array_keys($units))->orderBy('id')->pluck('name')->join(', ', ' dan ') ?: 'gudangnya';
    }

    /** @return array<string, int> "type:id" => units */
    private static function lines(?OrderShipment $parcel): array
    {
        $lines = [];

        foreach ($parcel->lines ?? [] as $line) {
            $product = $line->purchasable_type.':'.$line->purchasable_id;
            $lines[$product] = ($lines[$product] ?? 0) + max(0, (int) $line->qty);
        }

        return $lines;
    }
}
