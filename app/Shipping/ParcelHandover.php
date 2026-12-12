<?php

declare(strict_types=1);

namespace App\Shipping;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Models\OrderShipment;
use Illuminate\Database\Eloquent\Collection;
use Shopper\Core\Enum\ShipmentStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderShipping;

/**
 * Which of an order's goods the courier already has. A parcel's own status
 * says when the courier collected it. A Shopper shipping row under a parcel's
 * resi is that parcel's record, not more evidence: the provider sync mirrors
 * a parcel there as "in transit" from the moment it is labeled, and staff
 * events on a manual parcel's row are copied onto the parcel
 * (MirrorManualShopperShipping). Any other Shopper row speaks for the order
 * items linked to it, or, linked to none, for the whole order.
 */
final class ParcelHandover
{
    /**
     * Parcels that still count: not cancelled, not replaced by a reship.
     *
     * @param  Collection<int, OrderShipment>  $shipments
     * @return Collection<int, OrderShipment>
     */
    public static function live(Collection $shipments): Collection
    {
        return $shipments->reject(static fn (OrderShipment $shipment): bool => self::isStale($shipment, $shipments))->values();
    }

    /**
     * Cancelled or reship-replaced parcels: their old resi must not count as
     * a live parcel having shipped.
     *
     * @param  Collection<int, OrderShipment>  $shipments
     * @return Collection<int, OrderShipment>
     */
    public static function stale(Collection $shipments): Collection
    {
        return $shipments->filter(static fn (OrderShipment $shipment): bool => self::isStale($shipment, $shipments))->values();
    }

    /**
     * For the pick list: the live parcels the courier has not collected, and
     * the order items a collected Shopper row carried. A booked resi still
     * waits for pickup. Null when a collected row is linked to no parcel and
     * no item: the whole order may have left.
     *
     * @param  Collection<int, OrderShipment>  $live
     * @param  Collection<int, OrderShipment>  $stale
     * @return array{parcels: Collection<int, OrderShipment>, items: list<int>}|null
     */
    public function stillHere(Order $order, Collection $live, Collection $stale): ?array
    {
        $carried = $this->carried($order, $live, $stale, self::collected(...));

        return $carried === null ? null : [
            'parcels' => self::notCollected($live, $carried['parcels']),
            'items' => $carried['items'],
        ];
    }

    /**
     * For a cancel: the live parcels it may close and release locally. A
     * booked resi stays with its driver (CancelShipmentsOnOrderCancelled), and
     * a booked Shopper row counts as gone, so stock is never released twice.
     *
     * @param  Collection<int, OrderShipment>  $live
     * @param  Collection<int, OrderShipment>  $stale
     * @return Collection<int, OrderShipment>
     */
    public function releasable(Order $order, Collection $live, Collection $stale): Collection
    {
        $carried = $this->carried($order, $live, $stale, self::booked(...));

        if ($carried === null) {
            return new Collection;
        }

        return self::notCollected($live, $carried['parcels'])
            ->reject(static fn (OrderShipment $shipment): bool => trim((string) ($shipment->awb ?: $shipment->tracking_number)) !== '')
            ->values();
    }

    /**
     * For an order without live parcels: whether a booked Shopper row says
     * goods left that no stale parcel's resi explains.
     *
     * @param  Collection<int, OrderShipment>  $stale
     */
    public function movedShippingExists(Order $order, Collection $stale): bool
    {
        $carried = $this->carried($order, new Collection, $stale, self::booked(...));

        return $carried === null || $carried['items'] !== [];
    }

    /**
     * What the Shopper rows that pass $counts carried beyond the parcels'
     * resis: live parcels holding a linked item's product, and the linked
     * items. Null when such a row is linked to nothing.
     *
     * @param  Collection<int, OrderShipment>  $live
     * @param  Collection<int, OrderShipment>  $stale
     * @param  callable(OrderShipping): bool  $counts
     * @return array{parcels: list<int>, items: list<int>}|null
     */
    private function carried(Order $order, Collection $live, Collection $stale, callable $counts): ?array
    {
        $order->loadMissing('items');
        $parcelsOnRecord = $live->concat($stale);
        $parcels = [];
        $items = [];

        foreach (OrderShipping::query()->where('order_id', $order->id)->get()->filter($counts) as $row) {
            $tracking = strtolower(trim((string) $row->tracking_number));

            if ($tracking !== '' && $parcelsOnRecord->contains(static fn (OrderShipment $s): bool => self::carriesResi($s, $tracking))) {
                continue;
            }

            $linkedItems = $order->items->where('order_shipping_id', $row->id);

            if ($linkedItems->isEmpty()) {
                return null;
            }

            array_push($items, ...$linkedItems->modelKeys());
            $products = $linkedItems->map(static fn ($item): string => $item->product_type.':'.$item->product_id)->all();

            foreach ($live as $shipment) {
                $shipment->loadMissing('lines');

                if ($shipment->lines->contains(static fn ($line): bool => in_array($line->purchasable_type.':'.$line->purchasable_id, $products, true))) {
                    $parcels[] = (int) $shipment->id;
                }
            }
        }

        return ['parcels' => $parcels, 'items' => $items];
    }

    /**
     * @param  Collection<int, OrderShipment>  $live
     * @param  list<int>  $carriedIds
     * @return Collection<int, OrderShipment>
     */
    private static function notCollected(Collection $live, array $carriedIds): Collection
    {
        return $live->reject(static fn (OrderShipment $shipment): bool => in_array((int) $shipment->id, $carriedIds, true)
            || NormalizeShipmentStatus::rank($shipment->status) >= NormalizeShipmentStatus::rank(NormalizeShipmentStatus::PICKED_UP))
            ->values();
    }

    /** A resi was entered or the row moved past pending. */
    private static function booked(OrderShipping $row): bool
    {
        $status = self::status($row);

        return trim((string) $row->tracking_number) !== '' || ($status !== '' && $status !== ShipmentStatus::Pending->value);
    }

    /** The courier has it: past pending, or a resi on a row from before Shopper recorded a status. */
    private static function collected(OrderShipping $row): bool
    {
        return self::booked($row) && self::status($row) !== ShipmentStatus::Pending->value;
    }

    private static function status(OrderShipping $row): string
    {
        return $row->status instanceof ShipmentStatus ? $row->status->value : (string) $row->status;
    }

    private static function carriesResi(OrderShipment $shipment, string $tracking): bool
    {
        return in_array($tracking, [strtolower(trim((string) $shipment->awb)), strtolower(trim((string) $shipment->tracking_number))], true);
    }

    /**
     * @param  Collection<int, OrderShipment>  $shipments
     */
    private static function isStale(OrderShipment $shipment, Collection $shipments): bool
    {
        return strtolower(trim((string) $shipment->status)) === NormalizeShipmentStatus::CANCELLED
            || ShipmentMetadata::isSupersededByReship($shipment, $shipments);
    }
}
