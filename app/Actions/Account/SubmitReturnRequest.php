<?php

declare(strict_types=1);

namespace App\Actions\Account;

use App\Actions\Cpanel\ProcessReturnRequest;
use App\Models\OrderNote;
use App\Models\OrderReturnRequest;
use App\Models\User;
use App\Support\DeliveredUnits;
use App\Support\StorageDisk;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Throwable;

final class SubmitReturnRequest
{
    public const WINDOW_DAYS = 7;

    public function canRequest(Order $order): bool
    {
        if (! in_array($order->payment_status, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded], true)) {
            return false;
        }

        $eligibleStatus = $order->status === OrderStatus::Completed
            || in_array($order->shipping_status, [ShippingStatus::Delivered, ShippingStatus::PartiallyDelivered], true)
            // Units of an earlier return came back. A parcel the courier sent
            // back reads the same, but the buyer never had those goods.
            || ($order->shipping_status === ShippingStatus::PartiallyReturned && ProcessReturnRequest::returnedStatus($order) !== null);

        if (! $eligibleStatus) {
            return false;
        }

        $referenceDate = $order->updated_at ?? $order->created_at;

        return $referenceDate === null || $referenceDate->greaterThanOrEqualTo(now()->subDays(self::WINDOW_DAYS));
    }

    /**
     * The units of each order line a new return can still claim (order item
     * id => units, never below 0): what handle() accepts for that line on its
     * own. Empty when the order takes no return at all. The order pages offer
     * the return form by this, so a line returned in full is not offered again.
     * Two lines of one product share its delivered units: each shows what is
     * left of them, and handle() counts the lines of one request together.
     *
     * @return array<int, int>
     */
    public function returnable(Order $order): array
    {
        if (! $this->canRequest($order)) {
            return [];
        }

        $order->loadMissing('items');
        [$requested, $delivered, $claimed] = $this->claims($order);
        $left = [];

        foreach ($order->items as $item) {
            $left[(int) $item->id] = max(0, self::left($item, $requested, $delivered, $claimed));
        }

        return $left;
    }

    /**
     * @param  list<array{order_item_id: int, qty: int}>  $requestedItems
     * @param  list<UploadedFile>  $evidenceFiles
     */
    public function handle(
        Order $order,
        User $customer,
        string $reason,
        ?string $description,
        array $requestedItems,
        array $evidenceFiles = [],
    ): OrderReturnRequest {
        if ((int) $order->customer_id !== (int) $customer->id) {
            abort(403);
        }

        if (! $this->canRequest($order)) {
            throw ValidationException::withMessages([
                'return' => __('Pesanan ini belum selesai dikirim atau sudah melewati batas waktu pengajuan retur (7 hari).'),
            ]);
        }

        // Store uploaded evidence files outside the order row lock so disk/S3
        // I/O never holds exclusive DB locks; clean them up if the transaction fails.
        $disk = StorageDisk::private();
        $evidencePaths = [];
        foreach ($evidenceFiles as $file) {
            if ($file instanceof UploadedFile) {
                $stored = $file->store('return-evidence/'.$order->id, StorageDisk::privateStoreOptions($disk));
                if (is_string($stored) && $stored !== '') {
                    $evidencePaths[] = $stored;
                }
            }
        }

        // Measured and written while the order row is held: two requests
        // sent together never both claim the same delivered unit.
        try {
            return DB::transaction(function () use ($order, $customer, $reason, $description, $requestedItems, $disk, $evidencePaths): OrderReturnRequest {
                $order = Order::query()->with('items')->lockForUpdate()->findOrFail($order->id);

                if (! $this->canRequest($order)) {
                    throw ValidationException::withMessages([
                        'return' => __('Pesanan ini belum selesai dikirim atau sudah melewati batas waktu pengajuan retur (7 hari).'),
                    ]);
                }

                $normalizedItems = $this->normalizedItems($order, $requestedItems);

                $returnRequest = OrderReturnRequest::query()->create([
                    'order_id' => $order->id,
                    'user_id' => $customer->id,
                    'status' => OrderReturnRequest::STATUS_REQUESTED,
                    'reason' => trim($reason),
                    'description' => $description !== null ? trim($description) : null,
                    'items' => $normalizedItems,
                    'evidence_paths' => $evidencePaths,
                    'evidence_disk' => $evidencePaths !== [] ? $disk : null,
                ]);

                OrderNote::query()->create([
                    'order_id' => $order->id,
                    'user_id' => $customer->id,
                    'type' => OrderNote::TYPE_AUDIT,
                    'body' => sprintf('Pelanggan mengajukan retur/RMA #%d (%s).', $returnRequest->id, trim($reason)),
                    'metadata' => ['return_request_id' => $returnRequest->id],
                ]);

                return $returnRequest;
            });
        } catch (Throwable $e) {
            foreach ($evidencePaths as $storedPath) {
                Storage::disk($disk)->delete($storedPath);
            }

            throw $e;
        }
    }

    /**
     * The requested lines, each at most what is left of it to return: its
     * ordered quantity, and the units of its product the order's live
     * parcels delivered (DeliveredUnits), less what other returns of the
     * order (not rejected) already claim.
     *
     * @param  list<array{order_item_id: int, qty: int}>  $requestedItems
     * @return list<array{order_item_id: int, name: string, sku: string|null, qty: int, unit_price_amount: int}>
     *
     * @throws ValidationException
     */
    private function normalizedItems(Order $order, array $requestedItems): array
    {
        $itemsById = $order->items->keyBy('id');
        [$alreadyRequestedQty, $delivered, $claimed] = $this->claims($order);

        $normalizedItems = [];
        foreach ($requestedItems as $entry) {
            $itemId = (int) ($entry['order_item_id'] ?? 0);
            $qty = (int) ($entry['qty'] ?? 0);
            $orderItem = $itemsById->get($itemId);

            if ($orderItem === null || $qty < 1) {
                throw ValidationException::withMessages([
                    'items' => __('Item retur atau jumlah tidak valid untuk pesanan ini.'),
                ]);
            }

            $key = DeliveredUnits::itemKey($orderItem);
            $remaining = self::left($orderItem, $alreadyRequestedQty, $delivered, $claimed);
            if ($qty > $remaining) {
                throw ValidationException::withMessages([
                    'items' => __('Jumlah retur untuk :name melebihi sisa qty yang tersedia (:remaining).', [
                        'name' => $orderItem->name,
                        'remaining' => max(0, $remaining),
                    ]),
                ]);
            }

            $alreadyRequestedQty[$itemId] = ($alreadyRequestedQty[$itemId] ?? 0) + $qty;
            $claimed[$key] = ($claimed[$key] ?? 0) + $qty;
            $normalizedItems[] = [
                'order_item_id' => $itemId,
                'name' => $orderItem->name,
                'sku' => $orderItem->sku,
                'qty' => $qty,
                'unit_price_amount' => (int) $orderItem->unit_price_amount,
            ];
        }

        if ($normalizedItems === []) {
            throw ValidationException::withMessages([
                'items' => __('Pilih minimal satu item untuk diajukan retur.'),
            ]);
        }

        return $normalizedItems;
    }

    /**
     * What the order's other returns (not rejected) already claim, per order
     * line and per product, next to the units its live parcels delivered.
     *
     * @return array{0: array<int, int>, 1: DeliveredUnits, 2: array<string, int>}
     */
    private function claims(Order $order): array
    {
        $delivered = DeliveredUnits::of($order);
        $existing = OrderReturnRequest::query()
            ->where('order_id', $order->id)
            ->whereNotIn('status', [OrderReturnRequest::STATUS_REJECTED])
            ->get();

        $requested = [];
        foreach ($existing as $return) {
            foreach ((array) $return->items as $row) {
                $id = (int) ($row['order_item_id'] ?? 0);
                $qty = (int) ($row['qty'] ?? 0);
                if ($id > 0 && $qty > 0) {
                    $requested[$id] = ($requested[$id] ?? 0) + $qty;
                }
            }
        }

        return [$requested, $delivered, $delivered->claimedBy($existing)];
    }

    /**
     * Units left of the line: of its ordered quantity, and of the delivered
     * units of its product. Below 0 when more was claimed than delivered.
     *
     * @param  array<int, int>  $requested  Order item id => units claimed
     * @param  array<string, int>  $claimed  Product key => units claimed
     */
    private static function left(OrderItem $item, array $requested, DeliveredUnits $delivered, array $claimed): int
    {
        $key = DeliveredUnits::itemKey($item);

        return min(
            (int) $item->quantity - ($requested[(int) $item->id] ?? 0),
            $delivered->units($key) - ($claimed[$key] ?? 0),
        );
    }
}
