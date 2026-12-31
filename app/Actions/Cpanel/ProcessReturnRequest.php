<?php

declare(strict_types=1);

namespace App\Actions\Cpanel;

use App\Actions\Notify\NotifyOrderCustomer;
use App\Actions\Orders\RecordOrderRefund;
use App\Enums\OrderNotificationType;
use App\Models\OrderNote;
use App\Models\OrderReturnRequest;
use App\Models\User;
use App\Stock\StockMovements;
use App\Stock\StockRecipe;
use App\Stock\StockRecipes;
use App\Support\DeliveredUnits;
use App\Support\OrderRefunds;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Shopper\Core\Enum\OrderRefundStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\OrderRefund;

final readonly class ProcessReturnRequest
{
    /** Stock history event of returned units put back into stock. */
    public const string RESTOCK_EVENT = 'rma_restock';

    public function __construct(
        private RecordOrderRefund $recordRefund,
        private NotifyOrderCustomer $notifyOrderCustomer,
    ) {}

    public function approve(OrderReturnRequest $returnRequest, User $actor, ?string $notes = null): OrderReturnRequest
    {
        return DB::transaction(function () use ($returnRequest, $actor, $notes): OrderReturnRequest {
            $locked = self::lockFor($returnRequest, OrderReturnRequest::STATUS_APPROVED);
            // The return request, then its order (as restock()): two
            // approvals of one order are measured one after the other.
            self::refuseBeyondDelivered($locked, Order::query()->with('items')->lockForUpdate()->findOrFail($locked->order_id));

            $locked->forceFill([
                'status' => OrderReturnRequest::STATUS_APPROVED,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'resolution_notes' => $notes,
            ])->save();

            OrderNote::query()->create([
                'order_id' => $locked->order_id,
                'user_id' => $actor->id,
                'type' => OrderNote::TYPE_AUDIT,
                'body' => sprintf('Permintaan retur #%d disetujui.', $locked->id),
            ]);

            $this->notifyCustomer($locked, OrderNotificationType::ReturnApproved, ['notes' => trim((string) $notes)]);

            return $locked->refresh();
        });
    }

    public function reject(OrderReturnRequest $returnRequest, User $actor, string $reason): OrderReturnRequest
    {
        return DB::transaction(function () use ($returnRequest, $actor, $reason): OrderReturnRequest {
            $locked = self::lockFor($returnRequest, OrderReturnRequest::STATUS_REJECTED);

            $locked->forceFill([
                'status' => OrderReturnRequest::STATUS_REJECTED,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'resolution_notes' => trim($reason),
            ])->save();

            OrderNote::query()->create([
                'order_id' => $locked->order_id,
                'user_id' => $actor->id,
                'type' => OrderNote::TYPE_AUDIT,
                'body' => sprintf('Permintaan retur #%d ditolak: %s', $locked->id, trim($reason)),
            ]);

            $this->notifyCustomer($locked, OrderNotificationType::ReturnRejected, ['reason' => trim($reason)]);

            return $locked->refresh();
        });
    }

    /**
     * Receives the returned units back into stock: a product staff split
     * over warehouses ($split) into those, else into $inventoryId when staff
     * chose the receiving warehouse, else into the warehouses the order's
     * parcels shipped them from (restockPlan()). Nothing is credited when
     * that origin is ambiguous (staff split it or choose the warehouse),
     * nor when it would credit more than was delivered: a warehouse gets
     * back at most the units it shipped and has not had back.
     *
     * @param  array<int, array<int, int>>  $split  Order item id => [inventory id => units]: the units of that item's product each warehouse receives, adding up to the units of it returned (splittable() lists the products to split)
     *
     * @throws RuntimeException
     */
    public function restock(OrderReturnRequest $returnRequest, User $actor, ?int $inventoryId = null, array $split = []): OrderReturnRequest
    {
        return DB::transaction(function () use ($returnRequest, $actor, $inventoryId, $split): OrderReturnRequest {
            $locked = OrderReturnRequest::query()->lockForUpdate()->findOrFail($returnRequest->id);

            if ($locked->restocked_at !== null) {
                return $locked;
            }

            self::refuseUnless($locked, OrderReturnRequest::STATUS_RESTOCKED);

            $order = Order::query()->with('items')->lockForUpdate()->findOrFail($locked->order_id);

            // Planned whole before any unit is credited: a refusal credits nothing.
            $credited = [];

            foreach (self::restockPlan($locked, $order, $inventoryId, $split) as [$purchasable, $deletedBundle, $credits]) {
                foreach ($credits as $targetInventory => $qty) {
                    $credited[$targetInventory] = ($credited[$targetInventory] ?? 0) + $qty;
                    $description = sprintf('Restock retur RMA #%d', $locked->id);

                    if ($purchasable instanceof Model) {
                        $purchasable->mutateStock($targetInventory, $qty, $qty, self::RESTOCK_EVENT, $description, $actor->id, $order);
                    } else {
                        StockMovements::bundle($deletedBundle, $qty, $targetInventory, $qty, self::RESTOCK_EVENT, $description, $actor->id, $order);
                    }
                }
            }

            $locked->forceFill([
                'status' => OrderReturnRequest::STATUS_RESTOCKED,
                'received_at' => $locked->received_at ?? now(),
                'restocked_at' => now(),
                'restock_inventory_id' => $inventoryId,
            ])->save();

            $order->forceFill(['shipping_status' => self::returnedStatus($order)])->save();

            OrderNote::query()->create([
                'order_id' => $order->id,
                'user_id' => $actor->id,
                'type' => OrderNote::TYPE_AUDIT,
                'body' => sprintf('Barang retur #%d diterima & dikembalikan ke stok gudang.', $locked->id),
                'metadata' => ['return_request_id' => $locked->id, 'inventory_id' => $inventoryId, 'restocked' => $credited],
            ]);

            $this->notifyCustomer($locked, OrderNotificationType::ReturnReceived, []);

            return $locked->refresh();
        });
    }

    /**
     * The shipping status of an order with goods received back; null when no
     * return of it was received.
     */
    public static function returnedStatus(Order $order): ?ShippingStatus
    {
        $received = OrderReturnRequest::query()
            ->where('order_id', $order->id)
            ->whereNotNull('restocked_at')
            ->get();

        return match (true) {
            $received->isEmpty() => null,
            DeliveredUnits::of($order)->allBackWith($received) => ShippingStatus::Returned,
            default => ShippingStatus::PartiallyReturned,
        };
    }

    /**
     * The returned products whose units came from more than one warehouse
     * that has not had them all back, each with what every such warehouse
     * shipped in received parcels and has not had back: what staff split on
     * the Returns page. Read only; restock() checks the split again under
     * the order lock.
     *
     * @return list<array{item_id: int, name: string, qty: int, warehouses: array<int, int>}>
     */
    public static function splittable(OrderReturnRequest $return): array
    {
        $order = Order::query()->with('items')->find($return->order_id);

        if (! $order instanceof Order) {
            return [];
        }

        $delivered = DeliveredUnits::of($order);
        $products = [];

        foreach (self::returnedProducts($return, $order) as $key => [$orderItem, $qty]) {
            $shipped = $delivered->byWarehouse($key);

            if ($shipped === null || self::restockable($orderItem, $order) === null) {
                continue;
            }

            $left = self::unitsLeft($shipped, self::restockedOf($orderItem, $order));

            if (count($left) > 1) {
                $products[] = ['item_id' => (int) $orderItem->id, 'name' => (string) $orderItem->name, 'qty' => $qty, 'warehouses' => $left];
            }
        }

        return $products;
    }

    public function refund(
        OrderReturnRequest $returnRequest,
        User $actor,
        int $amount,
        string $method = 'manual_bank_transfer',
        ?string $reference = null,
    ): OrderRefund {
        return DB::transaction(function () use ($returnRequest, $actor, $amount, $method, $reference): OrderRefund {
            $locked = self::lockFor($returnRequest, OrderReturnRequest::STATUS_REFUNDED);

            $refund = $this->recordRefund->handle(
                order: Order::query()->findOrFail($locked->order_id),
                amount: $amount,
                reason: 'Refund RMA #'.$locked->id.' — '.$locked->reason,
                actor: $actor,
                method: $method,
                reference: $reference,
                returnRequestId: $locked->id,
            );

            $locked->forceFill([
                'status' => OrderReturnRequest::STATUS_REFUNDED,
            ])->save();

            return $refund;
        });
    }

    /**
     * Settles a return with a refund staff already recorded on the order's
     * own refund form: no money moves, the two records are tied together.
     *
     * @throws RuntimeException
     */
    public function settleWith(OrderReturnRequest $returnRequest, OrderRefund $refund, User $actor): OrderReturnRequest
    {
        return DB::transaction(static function () use ($returnRequest, $refund, $actor): OrderReturnRequest {
            $locked = self::lockFor($returnRequest, OrderReturnRequest::STATUS_REFUNDED);

            $tied = self::untiedRefunds($locked)->whereKey($refund->id)->update(['return_request_id' => $locked->id]);

            if ($tied !== 1) {
                throw new RuntimeException('Refund itu bukan milik pesanan retur ini atau sudah dipakai untuk retur lain. Muat ulang halaman.');
            }

            $locked->forceFill(['status' => OrderReturnRequest::STATUS_REFUNDED])->save();

            OrderNote::query()->create([
                'order_id' => $locked->order_id,
                'user_id' => $actor->id,
                'type' => OrderNote::TYPE_AUDIT,
                'body' => sprintf('Refund (Ref: %s) dicatat sebagai pengembalian dana retur #%d.', $refund->reference, $locked->id),
                'metadata' => ['return_request_id' => $locked->id, 'refund_id' => $refund->id],
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Refunds paid out of the order's own payment that belong to no return yet.
     *
     * @return Builder<OrderRefund>
     */
    public static function untiedRefunds(OrderReturnRequest $returnRequest): Builder
    {
        return OrderRefund::query()
            ->where('order_id', $returnRequest->order_id)
            ->where('status', OrderRefundStatus::Refunded->value)
            ->whereNull('return_request_id')
            ->whereNull('payment_dispute_id');
    }

    /**
     * What the buyer paid for the returned units, at most what the order
     * still holds: the amount the refund form starts from.
     */
    public static function paidForReturned(OrderReturnRequest $returnRequest): int
    {
        $order = Order::query()->with('items')->find($returnRequest->order_id);

        if (! $order instanceof Order) {
            return 0;
        }

        $paid = 0.0;

        // Line by line: two lines of one product may carry different discounts.
        foreach ((array) $returnRequest->items as $entry) {
            $item = $order->items->firstWhere('id', (int) ($entry['order_item_id'] ?? 0));

            if (! $item instanceof OrderItem) {
                continue;
            }

            $line = (int) $item->unit_price_amount * (int) $item->quantity - (int) ($item->discount_amount ?? 0);
            $paid += $line * max(0, (int) ($entry['qty'] ?? 0)) / max(1, (int) $item->quantity);
        }

        return (int) min(round($paid), max(0, (int) $order->price_amount - OrderRefunds::of($order)));
    }

    /**
     * @param  array{reason?: string, notes?: string}  $context
     */
    private function notifyCustomer(OrderReturnRequest $returnRequest, OrderNotificationType $type, array $context): void
    {
        $this->notifyOrderCustomer->handle(
            Order::query()->findOrFail($returnRequest->order_id),
            $type,
            'return_request:'.$returnRequest->id,
            ['return_id' => $returnRequest->id, ...$context],
        );
    }

    private static function lockFor(OrderReturnRequest $returnRequest, string $status): OrderReturnRequest
    {
        $locked = OrderReturnRequest::query()->lockForUpdate()->findOrFail($returnRequest->id);
        self::refuseUnless($locked, $status);

        return $locked;
    }

    private static function refuseUnless(OrderReturnRequest $locked, string $status): void
    {
        if (! $locked->canMoveTo($status)) {
            throw new RuntimeException(sprintf('Retur #%d sudah diproses dengan status lain. Muat ulang halaman.', $locked->id));
        }
    }

    /**
     * A return approved claims its units: each product at most what the
     * order's live parcels delivered (DeliveredUnits), less what the
     * order's other approved returns claim. A request filed before a parcel
     * was cancelled, or before this rule, is refused here.
     *
     * @throws RuntimeException
     */
    private static function refuseBeyondDelivered(OrderReturnRequest $return, Order $order): void
    {
        $delivered = DeliveredUnits::of($order);
        $claimed = $delivered->claimedBy(OrderReturnRequest::query()
            ->where('order_id', $order->id)
            ->whereKeyNot($return->id)
            ->whereIn('status', [OrderReturnRequest::STATUS_APPROVED, OrderReturnRequest::STATUS_RECEIVED, OrderReturnRequest::STATUS_RESTOCKED, OrderReturnRequest::STATUS_REFUNDED])
            ->get());

        foreach ($delivered->claimedBy([$return]) as $key => $units) {
            $left = $delivered->units($key) - ($claimed[$key] ?? 0);

            if ($units > $left) {
                $item = $order->items->first(static fn (OrderItem $item): bool => DeliveredUnits::itemKey($item) === $key);

                throw new RuntimeException(__('Retur #:id melebihi barang yang diterima pelanggan: :name tinggal :units unit yang bisa diretur.', [
                    'id' => $return->id,
                    'name' => (string) $item?->name,
                    'units' => max(0, $left),
                ]));
            }
        }
    }

    /**
     * Where each returned product goes back into stock: [purchasable,
     * [inventory id => units]]. Never more than the order delivered of it
     * (DeliveredUnits: its received parcels, not cancelled, not replaced by
     * a reship) less what earlier returns of the order put back. Each
     * warehouse gets back at most the units its received parcels shipped
     * and it has not had back:
     *
     *   - staff's split: each warehouse its units, adding up to the return
     *     (an entered split counts, zeros included; only fields left empty
     *     leave the choice to the rules below);
     *   - staff's warehouse takes the units when it shipped that many; when
     *     it did not, the return is refused, unless staff split another
     *     product of it: then the rules below place this one;
     *   - one warehouse with units left: they go there;
     *   - several, and every unit they have left comes back: each gets its own;
     *   - several, and only part comes back: staff split or choose;
     *   - no parcel lists the product (an order recorded before parcels
     *     listed their lines): staff's split or warehouse, the store's only
     *     warehouse, or staff choose when it has several.
     *
     * @param  array<int, array<int, int>>  $split  Order item id => [inventory id => units]
     * @return list<array{0: Model|null, 1: StockRecipe|null, 2: array<int, int>}> the SKU, else the deleted bundle's recipe for this order, and the credits
     *
     * @throws RuntimeException More than was delivered, a split that does not hold, or the origin is ambiguous: nothing is credited
     */
    private static function restockPlan(OrderReturnRequest $return, Order $order, ?int $inventoryId, array $split): array
    {
        $delivered = DeliveredUnits::of($order);
        $splits = self::splitsByProduct($order, $split);
        $plan = [];

        foreach (self::returnedProducts($return, $order) as $key => [$orderItem, $qty]) {
            $restockable = self::restockable($orderItem, $order);

            if ($restockable === null) {
                continue;
            }

            $plan[] = [...$restockable, self::origin($orderItem, $order, $delivered->units($key), $delivered->byWarehouse($key), $qty, $inventoryId, $splits[$key] ?? null, $splits !== [])];
        }

        return $plan;
    }

    /**
     * What takes the returned units of the line's SKU back into stock: the
     * SKU; for a bundle deleted since, the components the order took for it
     * (they are still sold); nothing for a plain SKU deleted since.
     *
     * @return array{0: Model|null, 1: StockRecipe|null}|null
     */
    private static function restockable(OrderItem $orderItem, Order $order): ?array
    {
        $purchasable = self::resolvePurchasable($orderItem->product_type, (int) $orderItem->product_id);

        if ($purchasable !== null && method_exists($purchasable, 'mutateStock')) {
            return [$purchasable, null];
        }

        if (! is_string($orderItem->product_type) || $orderItem->product_type === '' || (int) $orderItem->product_id <= 0) {
            return null;
        }

        $recipe = StockRecipes::ofOrder($order, $orderItem->product_type, (int) $orderItem->product_id);

        return $recipe->bundle ? [null, $recipe] : null;
    }

    /**
     * The units of each product the return brings back, with its first
     * order line (two lines of one product are one product here).
     *
     * @return array<string, array{0: OrderItem, 1: int}>
     */
    private static function returnedProducts(OrderReturnRequest $return, Order $order): array
    {
        $returned = [];

        foreach ((array) $return->items as $entry) {
            $qty = (int) ($entry['qty'] ?? 0);
            $orderItem = $order->items->firstWhere('id', (int) ($entry['order_item_id'] ?? 0));

            if (! $orderItem instanceof OrderItem || $qty <= 0) {
                continue;
            }

            $key = DeliveredUnits::itemKey($orderItem);
            $returned[$key] ??= [$orderItem, 0];
            $returned[$key][1] += $qty;
        }

        return $returned;
    }

    /**
     * Staff's split keyed by product: the units of the lines of one product
     * add up per warehouse. A line of another order is refused.
     *
     * @param  array<int, array<int, int>>  $split
     * @return array<string, array<int, int>>
     *
     * @throws RuntimeException
     */
    private static function splitsByProduct(Order $order, array $split): array
    {
        $splits = [];

        foreach ($split as $orderItemId => $warehouses) {
            $orderItem = $order->items->firstWhere('id', (int) $orderItemId);

            if (! $orderItem instanceof OrderItem) {
                throw new RuntimeException(__('Pembagian gudang menyebut barang yang tidak ada di pesanan ini. Muat ulang halaman.'));
            }

            $key = DeliveredUnits::itemKey($orderItem);

            // Entered is entered, zeros too: it must add up to the return
            // (checkedSplit()), never fall back to the restock's own choice.
            if ($warehouses !== []) {
                $splits[$key] ??= [];
            }

            foreach ($warehouses as $inventory => $units) {
                if ((int) $units < 0) {
                    throw new RuntimeException(__('Unit per gudang tidak boleh kurang dari 0.'));
                }

                if ((int) $units > 0) {
                    $splits[$key][(int) $inventory] = ($splits[$key][(int) $inventory] ?? 0) + (int) $units;
                }
            }
        }

        return $splits;
    }

    /**
     * Units of the line's SKU earlier returns of this order already put back,
     * per warehouse: the SKU's own rows (a bundle's counts its bundles), not
     * the units a bundle of the order gave back to it as a component.
     *
     * @return Collection<int, int>
     */
    private static function restockedOf(OrderItem $orderItem, Order $order): Collection
    {
        return InventoryHistory::query()
            ->where('stockable_type', Relation::getMorphAlias((string) $orderItem->product_type))
            ->where('stockable_id', (int) $orderItem->product_id)
            ->whereNull('bundle_id')
            ->where('event', self::RESTOCK_EVENT)
            ->where('reference_type', $order->getMorphClass())
            ->where('reference_id', $order->getKey())
            ->groupBy('inventory_id')
            ->selectRaw('inventory_id, sum('.StockMovements::OWN_UNITS.') as units')
            ->pluck('units', 'inventory_id')
            ->map(static fn (mixed $units): int => (int) $units);
    }

    /**
     * What each warehouse shipped and has not had back; warehouses with
     * nothing left are left out.
     *
     * @param  array<int, int>  $shipped
     * @param  Collection<int, int>  $restocked
     * @return array<int, int>
     */
    private static function unitsLeft(array $shipped, Collection $restocked): array
    {
        $left = [];

        foreach ($shipped as $inventory => $units) {
            if (($units -= (int) ($restocked[$inventory] ?? 0)) > 0) {
                $left[$inventory] = $units;
            }
        }

        return $left;
    }

    /**
     * @param  array<int, int>|null  $shipped  Units each warehouse shipped in received parcels; null when no parcel lists the product
     * @param  array<int, int>|null  $split  Staff's split of this product: inventory id => units
     * @param  bool  $splitEntered  Staff split some product of the return: a product the receiving warehouse cannot take then goes back where it came from instead of being refused
     * @return array<int, int> inventory id => units
     *
     * @throws RuntimeException
     */
    private static function origin(OrderItem $orderItem, Order $order, int $delivered, ?array $shipped, int $qty, ?int $inventoryId, ?array $split, bool $splitEntered = false): array
    {
        $restocked = self::restockedOf($orderItem, $order);
        $returnable = $delivered - (int) $restocked->sum();

        if ($qty > $returnable) {
            throw new RuntimeException(__('Barang retur ini melebihi yang diterima pelanggan: tinggal :units unit yang bisa dikembalikan ke stok.', ['units' => max(0, $returnable)]));
        }

        if ($split !== null) {
            return self::checkedSplit($split, $qty, $shipped === null ? null : self::unitsLeft($shipped, $restocked));
        }

        if ($shipped === null) {
            if ($inventoryId !== null) {
                return [$inventoryId => $qty];
            }

            $only = Inventory::query()->limit(2)->pluck('id');

            if ($only->count() === 1) {
                return [(int) $only->first() => $qty];
            }

            throw new RuntimeException(__('Barang retur ini dikirim dari beberapa gudang. Pilih gudang penerima untuk mengembalikan stoknya.'));
        }

        $left = self::unitsLeft($shipped, $restocked);

        if ($inventoryId !== null && $qty <= ($left[$inventoryId] ?? 0)) {
            return [$inventoryId => $qty];
        }

        // Alone, the receiving warehouse is staff's whole instruction: one
        // that did not ship the units is refused. Beside a split it is only
        // for the products it can take; the others go back where they came
        // from, as if none was chosen.
        if ($inventoryId !== null && ! $splitEntered) {
            throw new RuntimeException(__('Gudang ini hanya mengirim :units unit barang retur ini yang belum kembali. Pilih gudang yang mengirimnya.', ['units' => $left[$inventoryId] ?? 0]));
        }

        if (count($left) === 1 && $qty <= reset($left)) {
            return [array_key_first($left) => $qty];
        }

        if ($left !== [] && array_sum($left) === $qty) {
            return $left;
        }

        throw new RuntimeException(__('Barang retur ini dikirim dari beberapa gudang. Pilih gudang penerima untuk mengembalikan stoknya.'));
    }

    /**
     * Staff's split, as long as it adds up to the units returned and gives
     * each warehouse at most what it shipped and has not had back ($left;
     * null for a product no parcel lists: any existing warehouse).
     *
     * @param  array<int, int>  $split
     * @param  array<int, int>|null  $left
     * @return array<int, int>
     *
     * @throws RuntimeException
     */
    private static function checkedSplit(array $split, int $qty, ?array $left): array
    {
        if (array_sum($split) !== $qty) {
            throw new RuntimeException(__('Pembagian per gudang (:total unit) harus sama dengan jumlah barang retur (:qty unit).', ['total' => array_sum($split), 'qty' => $qty]));
        }

        foreach ($split as $inventory => $units) {
            if ($left === null && Inventory::query()->whereKey($inventory)->doesntExist()) {
                throw new RuntimeException(__('Gudang penerima tidak ditemukan. Muat ulang halaman.'));
            }

            if ($left !== null && $units > ($left[$inventory] ?? 0)) {
                throw new RuntimeException(__('Gudang ini hanya mengirim :units unit barang retur ini yang belum kembali. Pilih gudang yang mengirimnya.', ['units' => $left[$inventory] ?? 0]));
            }
        }

        return $split;
    }

    private static function resolvePurchasable(mixed $type, int $id): ?Model
    {
        if (! is_string($type) || $type === '' || $id <= 0) {
            return null;
        }

        $class = Relation::getMorphedModel($type) ?? $type;

        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        return $class::query()->find($id);
    }
}
