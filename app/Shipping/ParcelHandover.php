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
 * Which of an order's parcels the courier already has. A parcel left the
 * warehouse when its own status says so (picked up or later) or when a
 * Shopper shipping row that moved (resi entered, or past pending) belongs to
 * it. A moved Shopper row that matches no parcel means the whole order may
 * have left, so none of its parcels counts as still in the warehouse.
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
     * Live parcels whose goods are still in the warehouse. Per parcel, so a
     * split order's Surabaya parcel can wait while Jakarta's travels.
     *
     * @param  Collection<int, OrderShipment>  $live
     * @param  Collection<int, OrderShipment>  $stale
     * @return Collection<int, OrderShipment>
     */
    public function atWarehouse(Order $order, Collection $live, Collection $stale): Collection
    {
        if ($live->isEmpty()) {
            return new Collection;
        }

        $order->loadMissing('items');
        $handedOverIds = [];

        foreach ($this->movedShippings($order) as $row) {
            $tracking = strtolower(trim((string) $row->tracking_number));
            $matchedByTracking = $tracking !== ''
                ? $live->first(static fn (OrderShipment $s): bool => self::carriesResi($s, $tracking))
                : null;

            if ($matchedByTracking instanceof OrderShipment) {
                $handedOverIds[] = (int) $matchedByTracking->id;

                continue;
            }

            if ($tracking !== '' && $stale->contains(static fn (OrderShipment $s): bool => self::carriesResi($s, $tracking))) {
                continue;
            }

            $linkedItems = $order->items->where('order_shipping_id', $row->id);
            if ($linkedItems->isNotEmpty()) {
                foreach ($live as $s) {
                    $s->loadMissing('lines');
                    foreach ($s->lines as $line) {
                        if ($linkedItems->contains(static fn ($item): bool => (int) $item->product_id === (int) $line->purchasable_id && (string) $item->product_type === (string) $line->purchasable_type)) {
                            $handedOverIds[] = (int) $s->id;
                        }
                    }
                }

                continue;
            }

            // Unmapped moved OrderShipping (no tracking & no item link, e.g. PickedUp without tracking):
            // conservatively treat the whole order as having left the warehouse so stock isn't double-released.
            return new Collection;
        }

        return $live->reject(static fn (OrderShipment $shipment): bool => in_array((int) $shipment->id, $handedOverIds, true)
            || NormalizeShipmentStatus::rank($shipment->status) >= NormalizeShipmentStatus::rank(NormalizeShipmentStatus::PICKED_UP))
            ->values();
    }

    /**
     * Whether a Shopper shipping row moved that no stale parcel's resi
     * explains: for an order without live parcels, its goods left.
     *
     * @param  Collection<int, OrderShipment>|null  $stale
     */
    public function movedShippingExists(Order $order, ?Collection $stale = null): bool
    {
        $staleResis = $stale?->flatMap(static fn (OrderShipment $s): array => [
            strtolower(trim((string) $s->awb)),
            strtolower(trim((string) $s->tracking_number)),
        ])->filter()->unique()->values()->all() ?? [];

        return $this->movedShippings($order)->contains(static function (OrderShipping $row) use ($staleResis): bool {
            if ($staleResis === []) {
                return true;
            }

            $tracking = strtolower(trim((string) $row->tracking_number));

            return $tracking === '' || ! in_array($tracking, $staleResis, true);
        });
    }

    /**
     * @return Collection<int, OrderShipping>
     */
    private function movedShippings(Order $order): Collection
    {
        return OrderShipping::query()->where('order_id', $order->id)->get()->filter(static function (OrderShipping $row): bool {
            $status = $row->status instanceof ShipmentStatus ? $row->status->value : (string) $row->status;

            return trim((string) $row->tracking_number) !== '' || ($status !== '' && $status !== ShipmentStatus::Pending->value);
        });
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
