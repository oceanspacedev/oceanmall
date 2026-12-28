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
    /** Parcel statuses from before the courier's first scan. */
    private const array WAITING = ['', 'ready', NormalizeShipmentStatus::PENDING, NormalizeShipmentStatus::LABELED];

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
     * A parcel booked with a provider that its courier has not collected yet.
     * The provider hands out the resi at booking, so that resi does not say
     * the parcel left; its tracking does. A resi staff typed in themselves
     * (no provider order number) does: they enter it when they hand the
     * parcel over, and no scan may ever follow.
     */
    public static function awaitsPickup(OrderShipment $shipment): bool
    {
        return ShipmentMetadata::externalReference($shipment) !== null
            && in_array(strtolower(trim((string) $shipment->status)), self::WAITING, true);
    }

    /**
     * Whether no courier has the parcel: it waits for its courier under a
     * provider booking, or was never booked.
     */
    public static function waitsForCourier(OrderShipment $shipment): bool
    {
        return in_array(strtolower(trim((string) $shipment->status)), self::WAITING, true)
            && (ShipmentMetadata::externalReference($shipment) !== null || trim((string) ($shipment->awb ?: $shipment->tracking_number)) === '');
    }

    /**
     * A cancelled parcel that no courier had when it was cancelled: the save
     * that cancelled it found it waiting (OrderShipment::save()).
     */
    public static function withdrawnBeforePickup(OrderShipment $shipment): bool
    {
        return strtolower(trim((string) $shipment->status)) === NormalizeShipmentStatus::CANCELLED
            && is_string(data_get($shipment->metadata, ShipmentMetadata::WITHDRAWN_BEFORE_PICKUP_AT));
    }

    /**
     * A cancelled parcel its courier had when it was cancelled. A parcel
     * cancelled before this was recorded is neither this nor withdrawn.
     */
    public static function cancelledAfterPickup(OrderShipment $shipment): bool
    {
        return strtolower(trim((string) $shipment->status)) === NormalizeShipmentStatus::CANCELLED
            && is_string(data_get($shipment->metadata, ShipmentMetadata::CANCELLED_AFTER_PICKUP_AT));
    }

    /** Whether the parcel's own status says its courier is carrying it. */
    public static function withCourier(OrderShipment $shipment): bool
    {
        return in_array(strtolower(trim((string) $shipment->status)), [NormalizeShipmentStatus::PICKED_UP, NormalizeShipmentStatus::IN_TRANSIT], true);
    }

    /**
     * Whether a parcel waits for its courier and none has left the store: the
     * order counts as shipped from the resi on. A parcel of a split order that
     * is not booked yet has not left either.
     *
     * @param  Collection<int, OrderShipment>  $shipments
     */
    public static function allAwaitPickup(Collection $shipments): bool
    {
        $live = self::live($shipments);

        return $live->contains(self::awaitsPickup(...))
            && $live->every(static fn (OrderShipment $shipment): bool => self::awaitsPickup($shipment) || self::notBooked($shipment));
    }

    /**
     * Whether a courier collected a parcel that was booked with a provider,
     * and is still on its way with it.
     *
     * @param  Collection<int, OrderShipment>  $shipments
     */
    public static function collectedFromStore(Collection $shipments): bool
    {
        return self::live($shipments)->contains(static fn (OrderShipment $shipment): bool => ShipmentMetadata::externalReference($shipment) !== null
            && self::withCourier($shipment));
    }

    /** Whether every live parcel reached the buyer. */
    public static function allDelivered(Order $order): bool
    {
        $live = self::live(OrderShipment::query()->where('order_id', $order->id)->get());

        return $live->isNotEmpty()
            && $live->every(static fn (OrderShipment $shipment): bool => strtolower(trim((string) $shipment->status)) === NormalizeShipmentStatus::DELIVERED);
    }

    /**
     * allAwaitPickup() for a page of orders, in one query.
     *
     * @param  iterable<Order>  $orders
     * @return array<int, bool> order id => waits for pickup
     */
    public static function awaitingPickupAmong(iterable $orders): array
    {
        $ids = collect($orders)->map(static fn (Order $order): int => (int) $order->id)->all();
        $byOrder = $ids === [] ? collect() : OrderShipment::query()->whereIn('order_id', $ids)->get()->groupBy('order_id');

        return collect($ids)
            ->mapWithKeys(static fn (int $id): array => [$id => self::allAwaitPickup($byOrder->get($id) ?? new Collection)])
            ->all();
    }

    /**
     * Whether a courier is carrying goods of this order to the buyer: a live
     * parcel collected, or handed over under a resi staff typed in, and not
     * yet delivered, failed or sent back; or such a Shopper row no parcel
     * accounts for (an order recorded before warehouse parcels).
     */
    public function onTheRoad(Order $order): bool
    {
        $shipments = OrderShipment::query()->where('order_id', $order->id)->get();

        return self::live($shipments)->contains(static function (OrderShipment $shipment): bool {
            $status = strtolower(trim((string) $shipment->status));

            return self::withCourier($shipment)
                || (trim((string) ($shipment->awb ?: $shipment->tracking_number)) !== ''
                    && ShipmentMetadata::externalReference($shipment) === null
                    && in_array($status, self::WAITING, true));
        }) || $this->carried($order, $shipments, static fn (OrderShipping $row): bool => self::collected($row)
            && ! in_array(self::status($row), [ShipmentStatus::Delivered->value, ShipmentStatus::DeliveryFailed->value, ShipmentStatus::Returned->value], true)) !== [];
    }

    /**
     * For the pick list: the live parcels the courier has not collected, by
     * their own status, and the order items a collected Shopper row carried.
     * A booked resi still waits for pickup, and a row under another resi
     * accounts for its items' units, not for a parcel holding the same
     * product. Null when a collected row is linked to no parcel and no item:
     * the whole order may have left.
     *
     * @param  Collection<int, OrderShipment>  $live
     * @param  Collection<int, OrderShipment>  $stale
     * @return array{parcels: Collection<int, OrderShipment>, items: list<int>}|null
     */
    public function stillHere(Order $order, Collection $live, Collection $stale): ?array
    {
        $items = $this->carried($order, $live->concat($stale), self::collected(...));

        return $items === null ? null : ['parcels' => self::notCollected($live), 'items' => $items];
    }

    /**
     * For a cancel: the live parcels no courier collected and no resi stands
     * for. The cancel closes those no provider holds; a provider booking, with
     * or without its resi, stays with its driver (CancelShipmentsOnOrderCancelled)
     * until the provider withdraws it (ReturnWithdrawnParcelStock). A booked
     * Shopper row counts as gone with every parcel holding a product it
     * carried, so stock is never released twice.
     *
     * @param  Collection<int, OrderShipment>  $live
     * @param  Collection<int, OrderShipment>  $stale
     * @return Collection<int, OrderShipment>
     */
    public function releasable(Order $order, Collection $live, Collection $stale): Collection
    {
        $products = $this->carriedProducts($order, $live->concat($stale));

        if ($products === null) {
            return new Collection;
        }

        return self::notCollected($live)
            ->reject(static fn (OrderShipment $shipment): bool => trim((string) ($shipment->awb ?: $shipment->tracking_number)) !== ''
                || self::holdsAny($shipment, $products))
            ->values();
    }

    /**
     * For a parcel its provider withdrew before a courier came
     * (withdrawnBeforePickup()): whether its goods are still in the store,
     * by the rule releasable() applies to a booked Shopper row.
     *
     * @param  Collection<int, OrderShipment>  $parcels  every parcel on record
     */
    public function stayedInStore(Order $order, OrderShipment $parcel, Collection $parcels): bool
    {
        $products = $this->carriedProducts($order, $parcels);

        return $products !== null && ! self::holdsAny($parcel, $products);
    }

    /**
     * For an order without live parcels: whether a booked Shopper row says
     * goods left that no stale parcel's resi explains.
     *
     * @param  Collection<int, OrderShipment>  $stale
     */
    public function movedShippingExists(Order $order, Collection $stale): bool
    {
        $items = $this->carried($order, $stale, self::booked(...));

        return $items === null || $items !== [];
    }

    /**
     * The products ("type:id") a booked Shopper row carried beyond the
     * parcels' resis; null when such a row is linked to no item.
     *
     * @param  Collection<int, OrderShipment>  $parcels
     * @return list<string>|null
     */
    private function carriedProducts(Order $order, Collection $parcels): ?array
    {
        $items = $this->carried($order, $parcels, self::booked(...));

        return $items === null
            ? null
            : $order->items->whereIn('id', $items)->map(static fn ($item): string => $item->product_type.':'.$item->product_id)->values()->all();
    }

    /** @param  list<string>  $products */
    private static function holdsAny(OrderShipment $shipment, array $products): bool
    {
        return $shipment->loadMissing('lines')->lines->contains(static fn ($line): bool => in_array($line->purchasable_type.':'.$line->purchasable_id, $products, true));
    }

    /**
     * The order items the Shopper rows that pass $counts carried, beyond the
     * parcels' resis. Null when such a row is linked to no item.
     *
     * @param  Collection<int, OrderShipment>  $parcels  every parcel on record
     * @param  callable(OrderShipping): bool  $counts
     * @return list<int>|null
     */
    private function carried(Order $order, Collection $parcels, callable $counts): ?array
    {
        $order->loadMissing('items');
        $items = [];

        foreach (OrderShipping::query()->where('order_id', $order->id)->get()->filter($counts) as $row) {
            $tracking = strtolower(trim((string) $row->tracking_number));

            if ($tracking !== '' && $parcels->contains(static fn (OrderShipment $s): bool => self::carriesResi($s, $tracking))) {
                continue;
            }

            $linked = $order->items->where('order_shipping_id', $row->id)->modelKeys();

            if ($linked === []) {
                return null;
            }

            array_push($items, ...$linked);
        }

        return $items;
    }

    /**
     * @param  Collection<int, OrderShipment>  $live
     * @return Collection<int, OrderShipment>
     */
    private static function notCollected(Collection $live): Collection
    {
        return $live->reject(static fn (OrderShipment $shipment): bool => NormalizeShipmentStatus::rank($shipment->status) >= NormalizeShipmentStatus::rank(NormalizeShipmentStatus::PICKED_UP))
            ->values();
    }

    /** Neither a provider order nor a resi, and no scan. */
    private static function notBooked(OrderShipment $shipment): bool
    {
        return trim((string) ($shipment->awb ?: $shipment->tracking_number)) === ''
            && ShipmentMetadata::externalReference($shipment) === null
            && in_array(strtolower(trim((string) $shipment->status)), self::WAITING, true);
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
