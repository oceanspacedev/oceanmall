<?php

declare(strict_types=1);

namespace App\Actions\Cpanel;

use App\Actions\Notify\NotifyOrderCustomer;
use App\Actions\Orders\RecordOrderRefund;
use App\Enums\OrderNotificationType;
use App\Models\OrderNote;
use App\Models\OrderReturnRequest;
use App\Models\User;
use App\Support\DeliveredUnits;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\OrderRefund;

final readonly class ProcessReturnRequest
{
    private const string RESTOCK_EVENT = 'rma_restock';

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
     * Receives the returned units back into stock: into $inventoryId when
     * staff chose the receiving warehouse, else into the warehouses the
     * order's parcels shipped them from (restockPlan()). Nothing is credited
     * when that origin is ambiguous (staff choose the warehouse), nor when
     * it would credit more than was delivered: a warehouse gets back at
     * most the units it shipped and has not had back.
     *
     * @throws RuntimeException
     */
    public function restock(OrderReturnRequest $returnRequest, User $actor, ?int $inventoryId = null): OrderReturnRequest
    {
        return DB::transaction(function () use ($returnRequest, $actor, $inventoryId): OrderReturnRequest {
            $locked = OrderReturnRequest::query()->lockForUpdate()->findOrFail($returnRequest->id);

            if ($locked->restocked_at !== null) {
                return $locked;
            }

            self::refuseUnless($locked, OrderReturnRequest::STATUS_RESTOCKED);

            $order = Order::query()->with('items')->lockForUpdate()->findOrFail($locked->order_id);

            // Planned whole before any unit is credited: a refusal credits nothing.
            $credited = [];

            foreach (self::restockPlan($locked, $order, $inventoryId) as [$purchasable, $credits]) {
                foreach ($credits as $targetInventory => $qty) {
                    $credited[$targetInventory] = ($credited[$targetInventory] ?? 0) + $qty;
                    $purchasable->mutateStock(
                        $targetInventory,
                        $qty,
                        $qty,
                        self::RESTOCK_EVENT,
                        sprintf('Restock retur RMA #%d', $locked->id),
                        $actor->id,
                        $order,
                    );
                }
            }

            $locked->forceFill([
                'status' => OrderReturnRequest::STATUS_RESTOCKED,
                'received_at' => $locked->received_at ?? now(),
                'restocked_at' => now(),
                'restock_inventory_id' => $inventoryId,
            ])->save();

            $orderQty = (int) $order->items->sum('quantity');
            $returnedQty = array_sum(array_map(static fn (array $i): int => (int) ($i['qty'] ?? 0), (array) $locked->items));

            $order->forceFill([
                'shipping_status' => $returnedQty >= $orderQty ? ShippingStatus::Returned : ShippingStatus::PartiallyReturned,
            ])->save();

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
     * (DeliveredUnits: its live parcels, not cancelled, not replaced by a
     * reship) less what earlier returns of the order put back. Each
     * warehouse gets back at most the units its live parcels shipped and it
     * has not had back:
     *
     *   - staff's warehouse takes the units when it shipped that many;
     *   - one warehouse with units left: they go there;
     *   - several, and every unit they have left comes back: each gets its own;
     *   - several, and only part comes back: staff choose;
     *   - no parcel lists the product (an order recorded before parcels
     *     listed their lines): staff's warehouse, the store's only
     *     warehouse, or staff choose when it has several.
     *
     * @return list<array{0: Model, 1: array<int, int>}>
     *
     * @throws RuntimeException More than was delivered, or the origin is ambiguous: nothing is credited
     */
    private static function restockPlan(OrderReturnRequest $return, Order $order, ?int $inventoryId): array
    {
        $delivered = DeliveredUnits::of($order);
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

        $plan = [];

        foreach ($returned as $key => [$orderItem, $qty]) {
            $purchasable = self::resolvePurchasable($orderItem->product_type, (int) $orderItem->product_id);

            // A product deleted since is not put back.
            if ($purchasable === null || ! method_exists($purchasable, 'mutateStock') || ! method_exists($purchasable, 'inventoryHistories')) {
                continue;
            }

            $plan[] = [$purchasable, self::origin($purchasable, $order, $delivered->units($key), $delivered->byWarehouse($key), $qty, $inventoryId)];
        }

        return $plan;
    }

    /**
     * @param  array<int, int>|null  $shipped  Units each warehouse shipped in live parcels; null when no parcel lists the product
     * @return array<int, int> inventory id => units
     *
     * @throws RuntimeException
     */
    private static function origin(Model $purchasable, Order $order, int $delivered, ?array $shipped, int $qty, ?int $inventoryId): array
    {
        // Units earlier returns of this order already put back, per warehouse.
        $restocked = $purchasable->inventoryHistories()
            ->where('event', self::RESTOCK_EVENT)
            ->where('reference_type', $order->getMorphClass())
            ->where('reference_id', $order->getKey())
            ->groupBy('inventory_id')
            ->selectRaw('inventory_id, sum(quantity) as units')
            ->pluck('units', 'inventory_id')
            ->map(static fn (mixed $units): int => (int) $units);

        $returnable = $delivered - (int) $restocked->sum();

        if ($qty > $returnable) {
            throw new RuntimeException(__('Barang retur ini melebihi yang diterima pelanggan: tinggal :units unit yang bisa dikembalikan ke stok.', ['units' => max(0, $returnable)]));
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

        $left = [];

        foreach ($shipped as $inventory => $units) {
            if (($units -= (int) ($restocked[$inventory] ?? 0)) > 0) {
                $left[$inventory] = $units;
            }
        }

        if ($inventoryId !== null) {
            if ($qty > ($left[$inventoryId] ?? 0)) {
                throw new RuntimeException(__('Gudang ini hanya mengirim :units unit barang retur ini yang belum kembali. Pilih gudang yang mengirimnya.', ['units' => $left[$inventoryId] ?? 0]));
            }

            return [$inventoryId => $qty];
        }

        if (count($left) === 1 && $qty <= reset($left)) {
            return [array_key_first($left) => $qty];
        }

        if ($left !== [] && array_sum($left) === $qty) {
            return $left;
        }

        throw new RuntimeException(__('Barang retur ini dikirim dari beberapa gudang. Pilih gudang penerima untuk mengembalikan stoknya.'));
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
