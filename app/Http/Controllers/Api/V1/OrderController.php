<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Account\CancelCustomerOrder;
use App\Actions\Account\ConfirmOrderReceived;
use App\Actions\Account\SubmitReturnRequest;
use App\Actions\Account\UploadPaymentProof;
use App\Actions\Orders\RetryOrderPayment;
use App\Actions\Orders\SyncOrderPayment;
use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Actions\Shipping\RefreshShipmentTracking;
use App\Http\Controllers\Controller;
use App\Models\OrderPaymentProof;
use App\Models\OrderReturnRequest;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Payment\Exceptions\PaymentRetryRefused;
use App\Payment\PaymentActions;
use App\Shipping\AddressDestination;
use App\Shipping\ParcelHandover;
use App\Shipping\ShipmentMetadata;
use App\Shipping\ShipmentTimeline;
use App\Shipping\ShippingCapabilities;
use App\Support\BuyerBundleItems;
use App\Support\CarrierLogos;
use App\Support\CustomerCatalogPresenter;
use App\Support\OrderPaymentType;
use App\Support\OrderRefunds;
use App\Support\OrderTotals;
use App\Support\StorageDisk;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\Review;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class OrderController extends Controller
{
    /** Marketplace-style order tabs: key => query constraint. */
    private const TABS = ['unpaid', 'processing', 'shipped', 'completed', 'cancelled'];

    public function index(Request $request): JsonResponse
    {
        $user = $this->customer($request);
        $tab = in_array($request->query('status'), self::TABS, true) ? (string) $request->query('status') : null;

        $orders = Order::query()
            ->where('customer_id', $user->id)
            ->when($tab !== null, fn (Builder $query) => $this->applyTab($query, (string) $tab))
            ->with(['items.product', 'paymentMethod'])
            ->latest()
            ->paginate(10);

        $pageOrders = $orders->getCollection();
        $firstItems = $pageOrders
            ->map(static fn (Order $order) => $order->items->first())
            ->filter();
        if ($firstItems->isNotEmpty()) {
            (new Collection($firstItems->all()))->loadMorph('product', [
                ProductVariant::class => ['media', 'product.media'],
                Product::class => ['media'],
            ]);
        }

        $driverCodes = resolve(PaymentActions::class)->driverCodesForOrders($pageOrders);
        $awaitingPickup = ParcelHandover::awaitingPickupAmong($pageOrders);
        $counts = $this->tabCountsForUser((int) $user->id);

        return response()->json([
            'data' => $pageOrders
                ->map(fn (Order $order): array => [
                    ...$this->orderSummary($order, $driverCodes[(int) $order->id] ?? null),
                    'awaiting_pickup' => $awaitingPickup[(int) $order->id],
                ])
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'total' => $orders->total(),
                'counts' => $counts,
            ],
        ]);
    }

    /**
     * Compute all 5 marketplace order-tab counts in a single SQL aggregation
     * query instead of 5 separate COUNT(*) + subquery scans.
     *
     * @return array<string, int>
     */
    private function tabCountsForUser(int $userId): array
    {
        $ordersTable = shopper_table('orders');
        $methodsTable = shopper_table('payment_methods');

        $row = Order::query()
            ->leftJoin($methodsTable, "{$methodsTable}.id", '=', "{$ordersTable}.payment_method_id")
            ->where("{$ordersTable}.customer_id", $userId)
            ->selectRaw(
                "SUM(CASE WHEN {$ordersTable}.payment_status IN (?, ?) AND {$ordersTable}.shipping_status = ? AND {$ordersTable}.status NOT IN (?, ?, ?) AND COALESCE({$methodsTable}.slug, '') != 'cod' THEN 1 ELSE 0 END) as unpaid_cnt, "
                ."SUM(CASE WHEN ({$ordersTable}.payment_status IN (?, ?) OR {$methodsTable}.slug = 'cod') AND {$ordersTable}.status IN (?, ?) AND {$ordersTable}.shipping_status = ? THEN 1 ELSE 0 END) as processing_cnt, "
                ."SUM(CASE WHEN {$ordersTable}.payment_status NOT IN (?, ?) AND {$ordersTable}.status NOT IN (?, ?, ?) AND {$ordersTable}.shipping_status NOT IN (?, ?, ?) THEN 1 ELSE 0 END) as shipped_cnt, "
                ."SUM(CASE WHEN {$ordersTable}.status = ? AND {$ordersTable}.payment_status NOT IN (?, ?) THEN 1 ELSE 0 END) as completed_cnt, "
                ."SUM(CASE WHEN {$ordersTable}.status = ? OR {$ordersTable}.payment_status IN (?, ?) THEN 1 ELSE 0 END) as cancelled_cnt",
                [
                    PaymentStatus::Pending->value,
                    PaymentStatus::Authorized->value,
                    ShippingStatus::Unfulfilled->value,
                    OrderStatus::Cancelled->value,
                    OrderStatus::Archived->value,
                    OrderStatus::Completed->value,

                    PaymentStatus::Paid->value,
                    PaymentStatus::PartiallyRefunded->value,
                    OrderStatus::New->value,
                    OrderStatus::Processing->value,
                    ShippingStatus::Unfulfilled->value,

                    PaymentStatus::Voided->value,
                    PaymentStatus::Refunded->value,
                    OrderStatus::Cancelled->value,
                    OrderStatus::Completed->value,
                    OrderStatus::Archived->value,
                    ShippingStatus::Unfulfilled->value,
                    ShippingStatus::Returned->value,
                    ShippingStatus::PartiallyReturned->value,

                    OrderStatus::Completed->value,
                    PaymentStatus::Voided->value,
                    PaymentStatus::Refunded->value,

                    OrderStatus::Cancelled->value,
                    PaymentStatus::Voided->value,
                    PaymentStatus::Refunded->value,
                ],
            )
            ->first();

        return [
            'unpaid' => (int) ($row?->unpaid_cnt ?? 0),
            'processing' => (int) ($row?->processing_cnt ?? 0),
            'shipped' => (int) ($row?->shipped_cnt ?? 0),
            'completed' => (int) ($row?->completed_cnt ?? 0),
            'cancelled' => (int) ($row?->cancelled_cnt ?? 0),
        ];
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    private function applyTab(Builder $query, string $tab): Builder
    {
        $closedPayment = [PaymentStatus::Voided, PaymentStatus::Refunded];

        return match ($tab) {
            'unpaid' => $query->whereIn('payment_status', [PaymentStatus::Pending, PaymentStatus::Authorized])
                ->where('shipping_status', ShippingStatus::Unfulfilled)
                ->whereNotIn('status', [OrderStatus::Cancelled, OrderStatus::Archived, OrderStatus::Completed])
                ->whereDoesntHave('paymentMethod', static fn (Builder $pm) => $pm->where('slug', 'cod')),
            'processing' => $query
                ->where(static function (Builder $q): void {
                    $q->whereIn('payment_status', [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded])
                        ->orWhereHas('paymentMethod', static fn (Builder $pm) => $pm->where('slug', 'cod'));
                })
                ->whereIn('status', [OrderStatus::New, OrderStatus::Processing])
                ->where('shipping_status', ShippingStatus::Unfulfilled),
            'shipped' => $query->whereNotIn('payment_status', $closedPayment)
                ->whereNotIn('status', [OrderStatus::Cancelled, OrderStatus::Completed, OrderStatus::Archived])
                ->whereNotIn('shipping_status', [ShippingStatus::Unfulfilled, ShippingStatus::Returned, ShippingStatus::PartiallyReturned]),
            'completed' => $query->where('status', OrderStatus::Completed)
                ->whereNotIn('payment_status', $closedPayment),
            'cancelled' => $query->where(fn (Builder $q) => $q->where('status', OrderStatus::Cancelled)->orWhereIn('payment_status', $closedPayment)),
            default => $query,
        };
    }

    public function show(Request $request, string $number): JsonResponse
    {
        $order = $this->ownedOrder($request, $number);
        $user = $this->customer($request);
        $order->load(['items.product', 'shippingAddress', 'shippingOption', 'paymentMethod']);
        $order->items->loadMorph('product', [
            ProductVariant::class => ['media', 'product.media'],
            Product::class => ['media'],
        ]);

        $orderShipments = OrderShipment::query()
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->get();
        $timelines = ShipmentTimeline::forShipments((int) $order->id, $orderShipments);
        $shippingCapabilities = resolve(ShippingCapabilities::class);

        $shipments = $orderShipments
            ->map(static function (OrderShipment $shipment) use ($orderShipments, $timelines, $shippingCapabilities): array {
                $history = array_map(
                    static fn (array $event): array => [...$event, 'date' => $event['datetime']],
                    $timelines[(int) $shipment->id] ?? [],
                );
                $hasAwb = filled($shipment->awb)
                    || filled($shipment->tracking_number)
                    || collect((array) $shipment->metadata)->contains(
                        static fn (mixed $bucket): bool => is_array($bucket) && filled($bucket['awb'] ?? null),
                    );
                $isCancelled = strtolower(trim((string) $shipment->status)) === NormalizeShipmentStatus::CANCELLED;
                $isSuperseded = ShipmentMetadata::isSupersededByReship($shipment, $orderShipments);

                return [
                    'id' => $shipment->id,
                    'status' => $shipment->status,
                    'is_superseded' => $isSuperseded,
                    'awaiting_pickup' => ParcelHandover::awaitsPickup($shipment),
                    'awb' => $shipment->awb,
                    'tracking_number' => $shipment->tracking_number,
                    'carrier' => $shipment->carrier_name ?? $shipment->carrier_code,
                    'service' => $shipment->service_name ?? $shipment->service_code,
                    'carrier_logo' => resolve(CarrierLogos::class)->forCode($shipment->carrier_code),
                    'cost' => $shipment->cost,
                    'can_track' => ! $isCancelled && ! $isSuperseded && $hasAwb && $shippingCapabilities->trackerFor($shipment) !== null,
                    'tracking_history' => $history,
                ];
            })
            ->values()
            ->all();

        $payments = resolve(PaymentActions::class);
        $paymentAction = $payments->forOrder($order);
        $presenter = resolve(CustomerCatalogPresenter::class);
        $totals = OrderTotals::of($order, $orderShipments);

        // Server-verified "already reviewed" flag per purchased product (resolves variants to parent Product id).
        $productIds = $order->items->map(static function ($item): ?int {
            if ($item->product instanceof ProductVariant) {
                return (int) $item->product->product_id;
            }
            if ($item->product instanceof Product) {
                return (int) $item->product->id;
            }

            return $item->product_type === 'product' ? (int) $item->product_id : null;
        })->filter()->unique()->values()->all();

        $reviewedProductIds = $productIds !== []
            ? Review::query()
                ->where('author_type', $user->getMorphClass())
                ->where('author_id', $user->id)
                ->where('reviewrateable_type', (new Product)->getMorphClass())
                ->whereIn('reviewrateable_id', $productIds)
                ->pluck('reviewrateable_id')
                ->map(static fn ($id): int => (int) $id)
                ->all()
            : [];

        $refundedTotal = OrderRefunds::shownTo($order);

        $proofs = OrderPaymentProof::query()
            ->where('order_id', $order->id)
            ->latest('id')
            ->get()
            ->map(static fn (OrderPaymentProof $proof): array => [
                'id' => $proof->id,
                'status' => $proof->status,
                'original_name' => $proof->original_name,
                'sender_name' => $proof->sender_name,
                'sender_bank' => $proof->sender_bank,
                'transfer_amount' => $proof->transfer_amount,
                'verification_notes' => $proof->verification_notes,
                'created_at' => optional($proof->created_at)?->toIso8601String(),
            ])
            ->values()
            ->all();

        $returns = OrderReturnRequest::query()
            ->where('order_id', $order->id)
            ->latest('id')
            ->get()
            ->map(static fn (OrderReturnRequest $r): array => [
                'id' => $r->id,
                'status' => $r->status,
                'reason' => $r->reason,
                'description' => $r->description,
                'items' => $r->items,
                'resolution_notes' => $r->resolution_notes,
                'created_at' => optional($r->created_at)?->toIso8601String(),
            ])
            ->values()
            ->all();

        // What a new return could still claim, per line: the form offers only that.
        $returnable = resolve(SubmitReturnRequest::class)->returnable($order);
        $unusablePayments = OrderRefunds::unusablePayments($order);
        $bundles = BuyerBundleItems::ofOrder($order);

        return response()->json([
            'data' => [
                ...$this->orderSummary($order),
                'awaiting_pickup' => ParcelHandover::allAwaitPickup($orderShipments),
                // A cancelled order's VA or QR its provider still takes money for.
                'open_charge_until' => $payments->openChargeUntil($order)?->toIso8601String(),
                // Builds before unusable_payments format this one amount in the order's currency.
                'unusable_payment' => collect($unusablePayments)->firstWhere('currency', strtoupper((string) $order->currency_code))['amount'] ?? 0,
                'unusable_payments' => $unusablePayments,
                'server_time' => now()->toIso8601String(),
                'items' => $order->items->map(static function ($item) use ($presenter, $reviewedProductIds, $returnable, $bundles): array {
                    $parentId = $item->product instanceof ProductVariant
                        ? (int) $item->product->product_id
                        : (int) ($item->product?->id ?? ($item->product_type === 'product' ? $item->product_id : 0));

                    return [
                        'id' => $item->id,
                        'name' => $item->name,
                        'sku' => $item->sku,
                        'quantity' => (int) $item->quantity,
                        'returnable_quantity' => (int) ($returnable[(int) $item->id] ?? 0),
                        'unit_price' => (int) $item->unit_price_amount,
                        'thumbnail' => $presenter->purchasableThumbnail($item->product),
                        'slug' => $presenter->purchasableSlug($item->product),
                        'reviewed' => $parentId > 0 && in_array($parentId, $reviewedProductIds, true),
                        'bundle_items' => $bundles[(int) $item->id] ?? null,
                    ];
                })->values()->all(),
                'shipping_address' => $this->shippingAddressPayload($order),
                'totals' => [
                    'subtotal' => $totals['subtotal'],
                    'shipping' => $totals['shipping'],
                    'adjustment' => $totals['total'] - $totals['subtotal'] - $totals['shipping'],
                    'total' => $totals['total'],
                ],
                'breakdown' => [
                    'subtotal' => $totals['subtotal'],
                    'discount' => $totals['discount'],
                    'tax' => $totals['tax'],
                    'tax_inclusive' => $totals['tax_inclusive'],
                    'shipping' => $totals['shipping'],
                    'refunded' => $refundedTotal,
                    'refund_due' => OrderRefunds::owed($order),
                    'total' => (int) $order->price_amount,
                ],
                'shipments' => $shipments,
                'payment_action' => $paymentAction,
                'payment' => PaymentActions::legacyInstructions($paymentAction),
                'can_retry_payment' => $payments->canRetry($order),
                'can_cancel' => resolve(CancelCustomerOrder::class)->canCancel($order),
                'can_request_return' => array_sum($returnable) > 0,
                'can_upload_payment_proof' => resolve(UploadPaymentProof::class)->canUpload($order),
                'invoice_number' => $order->invoice_number,
                'invoice_url' => $order->status !== OrderStatus::Cancelled
                    ? URL::temporarySignedRoute('orders.invoice.signed', now()->addHours(2), ['order' => $order->public_id])
                    : null,
                'is_cod' => OrderPaymentType::isCod($order),
                'payment_proofs' => $proofs,
                'return_requests' => $returns,
            ],
        ]);
    }

    public function retryPayment(Request $request, string $number): JsonResponse
    {
        $order = $this->ownedOrder($request, $number);

        try {
            $action = resolve(RetryOrderPayment::class)->handle($order, [
                'return_url' => route('payment.return.mobile', ['order' => $order->number]),
            ]);
        } catch (Throwable $e) {
            report($e);

            // Driver messages are English and may carry gateway details; show
            // the customer something actionable instead.
            $message = match ($e instanceof PaymentRetryRefused ? $e->reason : null) {
                PaymentRetryRefused::ALREADY_PAID => 'Pesanan ini sudah dibayar. Tarik untuk memperbarui status.',
                PaymentRetryRefused::NOT_ELIGIBLE => 'Pembayaran pesanan ini tidak bisa diulang.',
                default => 'Belum bisa membuat ulang pembayaran. Coba lagi sebentar.',
            };

            return response()->json(['message' => $message], 422);
        }

        return response()->json(['data' => [
            'payment_action' => $action,
            'payment' => PaymentActions::legacyInstructions($action),
        ]]);
    }

    public function syncPayment(Request $request, string $number): JsonResponse
    {
        $order = $this->ownedOrder($request, $number);

        try {
            $result = resolve(SyncOrderPayment::class)->handle($order);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'Belum bisa cek status pembayaran.'], 422);
        }

        $order->refresh();
        $action = resolve(PaymentActions::class)->forOrder($order);

        return response()->json([
            'data' => [
                'sync' => $result,
                'payment_status' => $order->payment_status->value,
                'payment_action' => $action,
                'payment' => PaymentActions::legacyInstructions($action),
            ],
        ]);
    }

    public function track(Request $request, string $number, int $shipment): JsonResponse
    {
        $order = $this->ownedOrder($request, $number);
        // A bare 404: firstOrFail()'s message names the model.
        $row = OrderShipment::query()
            ->where('order_id', $order->id)
            ->where('id', $shipment)
            ->first() ?? abort(404);

        try {
            $asked = resolve(RefreshShipmentTracking::class)->handleForCustomer($row);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $this->normalizeTrackingErrorMessage($e)], 422);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'Gagal memperbarui pelacakan.'], 422);
        }

        // tracking_refreshed false: the parcel is final, or was refreshed
        // minutes ago (the stored tracking is returned as it is).
        $response = $this->show($request, $number);

        return $response->setData([...(array) $response->getData(true), 'tracking_refreshed' => $asked]);
    }

    public function confirmReceived(Request $request, string $number): JsonResponse
    {
        $order = $this->ownedOrder($request, $number);

        try {
            resolve(ConfirmOrderReceived::class)->handle($order);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => collect($e->errors())->flatten()->first() ?? 'Pesanan belum bisa ditandai diterima.',
                'errors' => $e->errors(),
            ], 422);
        }

        return $this->show($request, $number);
    }

    public function cancel(Request $request, string $number, CancelCustomerOrder $action): JsonResponse
    {
        $order = $this->ownedOrder($request, $number);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        try {
            $action->handle($order, $this->customer($request), $data['reason'] ?? null);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => collect($e->errors())->flatten()->first() ?? 'Pesanan belum bisa dibatalkan.',
                'errors' => $e->errors(),
            ], 422);
        }

        return $this->show($request, $number);
    }

    public function storeReturn(Request $request, string $number, SubmitReturnRequest $action): JsonResponse
    {
        $order = $this->ownedOrder($request, $number);
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.order_item_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'evidence' => ['nullable', 'array', 'max:5'],
            'evidence.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ]);

        try {
            $action->handle(
                order: $order,
                customer: $this->customer($request),
                reason: (string) $data['reason'],
                description: $data['description'] ?? null,
                requestedItems: $data['items'],
                evidenceFiles: $request->file('evidence', []),
            );
        } catch (ValidationException $e) {
            return response()->json([
                'message' => collect($e->errors())->flatten()->first() ?? 'Pengajuan retur tidak valid.',
                'errors' => $e->errors(),
            ], 422);
        }

        return $this->show($request, $number)->setStatusCode(201);
    }

    public function uploadProof(Request $request, string $number, UploadPaymentProof $action): JsonResponse
    {
        $order = $this->ownedOrder($request, $number);
        $data = $request->validate([
            'proof' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'sender_name' => ['nullable', 'string', 'max:120'],
            'sender_bank' => ['nullable', 'string', 'max:80'],
            'transfer_amount' => ['nullable', 'integer', 'min:1', 'max:'.UploadPaymentProof::MAX_TRANSFER_AMOUNT],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $action->handle(
                order: $order,
                customer: $this->customer($request),
                file: $request->file('proof'),
                senderName: $data['sender_name'] ?? null,
                senderBank: $data['sender_bank'] ?? null,
                transferAmount: isset($data['transfer_amount']) ? (int) $data['transfer_amount'] : null,
                notes: $data['notes'] ?? null,
            );
        } catch (ValidationException $e) {
            return response()->json([
                'message' => collect($e->errors())->flatten()->first() ?? 'Gagal mengunggah bukti transfer.',
                'errors' => $e->errors(),
            ], 422);
        }

        return $this->show($request, $number)->setStatusCode(201);
    }

    public function showProof(Request $request, string $number, int $proof): StreamedResponse
    {
        // One query for the order's own proof: another order's proof and a
        // missing one answer alike.
        $order = $this->ownedOrder($request, $number);
        $file = OrderPaymentProof::query()
            ->where('order_id', $order->id)
            ->whereKey($proof)
            ->first();
        abort_unless($file instanceof OrderPaymentProof, 404);

        return StorageDisk::streamPrivate($file->disk, $file->path, $file->original_name, [
            'Content-Type' => $file->mime_type,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function orderSummary(Order $order, ?string $paymentDriver = null): array
    {
        $first = $order->items->first();
        $presenter = resolve(CustomerCatalogPresenter::class);
        $paymentDriver ??= resolve(PaymentActions::class)->driverCode($order);

        return [
            'id' => $order->id,
            // The code of the order's web links (account/orders/{public_id}).
            'public_id' => $order->public_id,
            'number' => $order->number,
            'status' => $order->status->value,
            'payment_status' => $order->payment_status->value,
            'shipping_status' => $order->shipping_status->value,
            'amount' => (int) $order->price_amount,
            'currency' => $order->currency_code,
            'created_at' => optional($order->created_at)?->toIso8601String(),
            // Kept when staff archive a cancelled order, whose status then no longer says so.
            'cancelled_at' => $order->cancelled_at?->toIso8601String(),
            'item_count' => (int) $order->items->sum('quantity'),
            'line_count' => $order->items->count(),
            'first_item' => $first ? [
                'name' => $first->name,
                'quantity' => (int) $first->quantity,
                'thumbnail' => $presenter->purchasableThumbnail($first->product),
            ] : null,
            'payment_method' => $order->paymentMethod?->title,
            // As in the order tabs: cash on delivery is never "Belum bayar".
            'is_cod' => OrderPaymentType::isCod($order, $paymentDriver),
            // The driver the order pays through, not its method's current one.
            'payment_driver' => $paymentDriver,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function shippingAddressPayload(Order $order): ?array
    {
        $address = $order->shippingAddress;
        if ($address !== null) {
            return [
                'name' => trim($address->first_name.' '.$address->last_name),
                'phone' => $address->phone,
                'street_address' => $address->street_address,
                'street_address_plus' => $address->street_address_plus,
                'area' => implode(', ', array_filter([$address->city, $address->state, $address->postal_code])),
            ];
        }

        // Mobile checkout keeps the address on the order metadata.
        $metadata = $order->getAttribute('metadata');
        $metadata = is_string($metadata) ? json_decode($metadata, true) : $metadata;
        $stored = data_get($metadata, 'shipping_address');
        if (! is_array($stored)) {
            return null;
        }

        return [
            'name' => trim(($stored['first_name'] ?? '').' '.($stored['last_name'] ?? '')),
            'phone' => $stored['phone_number'] ?? null,
            'street_address' => $stored['street_address'] ?? '',
            'street_address_plus' => $stored['street_address_plus'] ?? null,
            'area' => AddressDestination::label($stored)
                ?? implode(', ', array_filter([$stored['city'] ?? null, $stored['state'] ?? null, $stored['postal_code'] ?? null])),
        ];
    }

    private function ownedOrder(Request $request, string $number): Order
    {
        // A bare 404, like a missing order: firstOrFail()'s message names the model.
        return Order::query()
            ->where('customer_id', $this->customer($request)->id)
            ->where('number', $number)
            ->first() ?? abort(404);
    }

    private function customer(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function normalizeTrackingErrorMessage(RuntimeException $e): string
    {
        $message = trim($e->getMessage());

        if ($message === 'This shipment has no airway bill (AWB) to track yet.') {
            return 'Nomor resi belum tersedia untuk paket ini.';
        }

        if ($message === 'No configured shipping provider can track this airway bill.') {
            return 'Pelacakan otomatis tidak tersedia untuk pengiriman ini. Riwayat pengiriman diperbarui oleh toko.';
        }

        if ($message === '' || preg_match('/\b(API error|not configured|exception|failed|http|invalid|airway bill|shipping provider)\b/i', $message) === 1) {
            report($e);

            return 'Gagal memperbarui pelacakan dari penyedia pengiriman. Coba lagi sebentar.';
        }

        return $message;
    }
}
