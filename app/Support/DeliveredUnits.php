<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Models\OrderReturnRequest;
use App\Models\OrderShipment;
use App\Shipping\ShipmentMetadata;
use Illuminate\Database\Eloquent\Relations\Relation;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;

/**
 * What an order's customer received of each product, read from its parcels:
 * the units its received parcels shipped, per warehouse. A parcel is
 * received when it is live (not cancelled, not replaced by a reship) and
 * delivered, or once the order is completed (the customer confirmed it,
 * staff completed it) and it neither failed nor went back to the store
 * (received()). Units a cancelled parcel held were released back to stock;
 * on an order not completed, units still waiting to ship or on their way
 * never reached the customer.
 * A product no parcel of the order lists (an order recorded before parcels
 * listed their lines) counts what its order lines ordered, from no known
 * warehouse; nothing when every parcel of the order was cancelled, failed or
 * went back to the store.
 *
 * A return is measured against it: the customer requests (SubmitReturnRequest),
 * staff approve and restock (ProcessReturnRequest) at most the units
 * delivered and not claimed by another return.
 */
final readonly class DeliveredUnits
{
    /** Parcel statuses whose goods the customer does not have. */
    private const array NOT_RECEIVED = [
        NormalizeShipmentStatus::CANCELLED,
        NormalizeShipmentStatus::DELIVERY_FAILED,
        NormalizeShipmentStatus::RETURNED,
    ];

    /**
     * @param  array<string, array<int, int>>  $shipped  Product key => [inventory id => units] in received parcels
     * @param  array<string, int>  $sent  Product key => units in parcels neither cancelled, replaced nor back at the store: with the customer or on their way
     * @param  array<string, true>  $recorded  Product keys a parcel of the order lists, cancelled ones included
     * @param  array<string, int>  $ordered  Product key => units the order lines ordered
     * @param  array<int, string>  $itemKeys  Order item id => product key
     * @param  bool  $noneArrived  Every parcel of the order was cancelled, failed or went back
     */
    private function __construct(
        private array $shipped,
        private array $sent,
        private array $recorded,
        private array $ordered,
        private array $itemKeys,
        private bool $noneArrived,
    ) {}

    public static function of(Order $order): self
    {
        $order->loadMissing('items');
        $shipments = OrderShipment::query()->with('lines')->where('order_id', $order->id)->get();
        $shipped = [];
        $sent = [];
        $recorded = [];

        $completed = $order->status === OrderStatus::Completed;

        foreach ($shipments as $shipment) {
            $superseded = ShipmentMetadata::isSupersededByReship($shipment, $shipments);
            $received = ! $superseded && self::received($shipment, $completed);
            $out = ! $superseded && ! in_array(self::status($shipment), [
                NormalizeShipmentStatus::CANCELLED,
                NormalizeShipmentStatus::RETURNED,
            ], true);

            foreach ($shipment->lines as $line) {
                $key = self::key((string) $line->purchasable_type, (int) $line->purchasable_id);
                $recorded[$key] = true;

                if ($out) {
                    $sent[$key] = ($sent[$key] ?? 0) + (int) $line->qty;
                }

                if ($received && (int) $line->qty > 0) {
                    $shipped[$key][(int) $shipment->inventory_id] = ($shipped[$key][(int) $shipment->inventory_id] ?? 0) + (int) $line->qty;
                }
            }
        }

        $ordered = [];
        $itemKeys = [];

        foreach ($order->items as $item) {
            $key = self::itemKey($item);
            $itemKeys[(int) $item->id] = $key;
            $ordered[$key] = ($ordered[$key] ?? 0) + (int) $item->quantity;
        }

        $noneArrived = $shipments->isNotEmpty() && $shipments->every(static fn (OrderShipment $shipment): bool => in_array(self::status($shipment), self::NOT_RECEIVED, true)
            || ShipmentMetadata::isSupersededByReship($shipment, $shipments));

        return new self($shipped, $sent, $recorded, $ordered, $itemKeys, $noneArrived);
    }

    /**
     * Whether the customer has the parcel: delivered; or, on a completed
     * order, anything but failed, sent back or cancelled. Staff complete an
     * order no provider tracks with its parcels as they stand: a manual
     * courier's last status, or a parcel picked up at the store ("Ambil di
     * toko") that never got a label.
     */
    private static function received(OrderShipment $shipment, bool $orderCompleted): bool
    {
        $status = self::status($shipment);

        return $status === NormalizeShipmentStatus::DELIVERED
            || ($orderCompleted && ! in_array($status, self::NOT_RECEIVED, true));
    }

    private static function status(OrderShipment $shipment): string
    {
        return strtolower(trim((string) $shipment->status));
    }

    /**
     * One product (or variant), however its morph type is spelled.
     */
    public static function key(string $type, int $id): string
    {
        return (Relation::getMorphedModel($type) ?? $type).'#'.$id;
    }

    public static function itemKey(OrderItem $item): string
    {
        return self::key((string) $item->product_type, (int) $item->product_id);
    }

    public function keyOfItem(int $orderItemId): ?string
    {
        return $this->itemKeys[$orderItemId] ?? null;
    }

    /**
     * Units of the product the customer received.
     */
    public function units(string $key): int
    {
        return isset($this->recorded[$key])
            ? array_sum($this->shipped[$key] ?? [])
            : ($this->noneArrived ? 0 : ($this->ordered[$key] ?? 0));
    }

    /**
     * The units of the product each warehouse shipped in received parcels; null
     * when no parcel lists the product (its warehouse is unknown).
     *
     * @return array<int, int>|null
     */
    public function byWarehouse(string $key): ?array
    {
        return isset($this->recorded[$key]) ? ($this->shipped[$key] ?? []) : null;
    }

    /**
     * Whether these returns bring back every unit of the order: none is left
     * with the customer or on its way. Units a cancelled parcel released, or
     * that came back undelivered, are not waited for.
     *
     * @param  iterable<OrderReturnRequest>  $returns
     */
    public function allBackWith(iterable $returns): bool
    {
        $claimed = $this->claimedBy($returns);

        return array_all($this->ordered, fn (int $ordered, string $key): bool => ($claimed[$key] ?? 0)
            >= (isset($this->recorded[$key]) ? ($this->sent[$key] ?? 0) : $ordered));
    }

    /**
     * The units of each product these returns of the order claim.
     *
     * @param  iterable<OrderReturnRequest>  $returns
     * @return array<string, int>
     */
    public function claimedBy(iterable $returns): array
    {
        $claimed = [];

        foreach ($returns as $return) {
            foreach ((array) $return->items as $row) {
                $key = $this->keyOfItem((int) ($row['order_item_id'] ?? 0));
                $qty = (int) ($row['qty'] ?? 0);

                if ($key !== null && $qty > 0) {
                    $claimed[$key] = ($claimed[$key] ?? 0) + $qty;
                }
            }
        }

        return $claimed;
    }
}
