<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Models\OrderReturnRequest;
use App\Models\OrderShipment;
use App\Shipping\ShipmentMetadata;
use Illuminate\Database\Eloquent\Relations\Relation;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;

/**
 * What an order's customer received of each product, read from its parcels:
 * the units its live parcels (not cancelled, not replaced by a reship)
 * shipped, per warehouse. Units a cancelled parcel held were released back
 * to stock and never delivered. A product no parcel of the order lists (an
 * order recorded before parcels listed their lines) counts what its order
 * lines ordered, from no known warehouse.
 *
 * A return is measured against it: the customer requests (SubmitReturnRequest),
 * staff approve and restock (ProcessReturnRequest) at most the units
 * delivered and not claimed by another return.
 */
final readonly class DeliveredUnits
{
    /**
     * @param  array<string, array<int, int>>  $shipped  Product key => [inventory id => units] in live parcels
     * @param  array<string, true>  $recorded  Product keys a parcel of the order lists, cancelled ones included
     * @param  array<string, int>  $ordered  Product key => units the order lines ordered
     * @param  array<int, string>  $itemKeys  Order item id => product key
     */
    private function __construct(
        private array $shipped,
        private array $recorded,
        private array $ordered,
        private array $itemKeys,
    ) {}

    public static function of(Order $order): self
    {
        $order->loadMissing('items');
        $shipments = OrderShipment::query()->with('lines')->where('order_id', $order->id)->get();
        $shipped = [];
        $recorded = [];

        foreach ($shipments as $shipment) {
            $live = strtolower(trim((string) $shipment->status)) !== NormalizeShipmentStatus::CANCELLED
                && ! ShipmentMetadata::isSupersededByReship($shipment, $shipments);

            foreach ($shipment->lines as $line) {
                $key = self::key((string) $line->purchasable_type, (int) $line->purchasable_id);
                $recorded[$key] = true;

                if ($live && (int) $line->qty > 0) {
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

        return new self($shipped, $recorded, $ordered, $itemKeys);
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
            : ($this->ordered[$key] ?? 0);
    }

    /**
     * The units of the product each warehouse shipped in live parcels; null
     * when no parcel lists the product (its warehouse is unknown).
     *
     * @return array<int, int>|null
     */
    public function byWarehouse(string $key): ?array
    {
        return isset($this->recorded[$key]) ? ($this->shipped[$key] ?? []) : null;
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
