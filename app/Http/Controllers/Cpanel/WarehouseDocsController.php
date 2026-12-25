<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cpanel;

use App\Http\Controllers\Controller;
use App\Models\OrderShipment;
use App\Shipping\ParcelHandover;
use App\Shipping\ShipmentMetadata;
use App\Support\OrderDocumentPdf;
use App\Support\OrderPaymentType;
use App\Support\OrderShipmentOpsPresenter;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;

/**
 * Warehouse printable pick-list, packing slip, and bulk thermal labels under /cpanel.
 */
final class WarehouseDocsController extends Controller
{
    public function __construct(private readonly ParcelHandover $handover) {}

    public function pickList(Request $request): View|Response
    {
        Gate::authorize('print-shipment-label');

        [$orders, $skipped] = Order::query()
            ->with(['items', 'shippingAddress', 'customer', 'paymentMethod'])
            ->whereIn('id', $this->parseOrderIds($request))
            ->orderBy('id')
            ->get()
            ->partition(static fn (Order $order): bool => OrderPaymentType::canFulfill($order));

        $warehouses = $this->pickListByWarehouse($orders);
        $generatedAt = now();

        if ($request->boolean('download')) {
            return response(
                OrderDocumentPdf::pickList($orders, $skipped, $warehouses, $generatedAt),
                200,
                [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'attachment; filename="pick-list-'.$generatedAt->format('Ymd-His').'.pdf"',
                ],
            );
        }

        return view('shopper.shipping.pick-list', [
            'orders' => $orders,
            'skipped' => $skipped,
            'warehouses' => $warehouses,
            'generatedAt' => $generatedAt,
        ]);
    }

    public function packingSlip(Request $request, Order $order, OrderShipmentOpsPresenter $presenter): View|Response
    {
        Gate::authorize('print-shipment-label', $order);

        $order->loadMissing(['items', 'shippingAddress', 'customer']);
        $shipments = $presenter->shipments($order);

        if ($request->boolean('download')) {
            $safeNumber = preg_replace('/[^A-Za-z0-9._-]+/', '-', trim((string) $order->number)) ?: (string) $order->id;

            return response(
                OrderDocumentPdf::packingSlip($order, $shipments),
                200,
                [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'attachment; filename="packing-slip-'.$safeNumber.'.pdf"',
                ],
            );
        }

        return view('shopper.shipping.packing-slip', [
            'order' => $order,
            'shipments' => $shipments,
        ]);
    }

    public function bulkLabels(Request $request, OrderShipmentOpsPresenter $presenter): View|Response
    {
        Gate::authorize('print-shipment-label');

        $ids = $this->parseOrderIds($request);
        $orders = Order::query()
            ->with(['items', 'shippingAddress', 'customer'])
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get();

        $labels = [];
        $hasCancelledShipments = false;
        $hasActiveShipments = false;

        foreach ($orders as $order) {
            foreach ($presenter->shipments($order) as $shipment) {
                if (strtolower((string) ($shipment['status'] ?? '')) === 'cancelled') {
                    $hasCancelledShipments = true;

                    continue;
                }

                if ((bool) ($shipment['is_superseded'] ?? false)) {
                    continue;
                }

                $hasActiveShipments = true;

                if (($shipment['can_print_label'] ?? false) !== true) {
                    continue;
                }

                $awb = trim((string) ($shipment['awb'] ?: $shipment['tracking_number'] ?: ''));
                if ($awb === '') {
                    continue;
                }

                $labels[] = [
                    'order' => $order,
                    'shipment' => $shipment,
                ];
            }
        }

        if ($labels === []) {
            $primaryOrder = $orders->count() === 1 ? $orders->first() : null;
            $message = (! $hasActiveShipments && $hasCancelledShipments)
                ? 'Stiker resi tidak tersedia untuk pengiriman yang sudah dibatalkan.'
                : 'Belum ada paket dengan nomor resi (AWB) valid yang siap dicetak.';

            return response()->view('shopper.shipping.label-error', [
                'order' => $primaryOrder,
                'message' => $message,
                'orderUrl' => $primaryOrder !== null
                    ? route('shopper.orders.detail', $primaryOrder)
                    : route('shopper.orders.index'),
            ], 422);
        }

        if ($request->boolean('download')) {
            return response(
                OrderDocumentPdf::bulkLabels($labels),
                200,
                [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'attachment; filename="bulk-labels-'.now()->format('Ymd-His').'.pdf"',
                ],
            );
        }

        return view('shopper.shipping.bulk-labels', [
            'labels' => $labels,
        ]);
    }

    /**
     * Goods to pick, per warehouse holding a live parcel the courier has not
     * collected (ParcelHandover). Goods no live parcel covers are listed under
     * "Gudang belum ditentukan", less the lines a collected Shopper shipment
     * carried and, once part of the order was refunded, those of a cancelled
     * parcel.
     *
     * @param  Collection<int, Order>  $orders
     * @return list<array{inventory_id: int|null, name: string, items: list<array{name: string, sku: string, qty: int, orders: list<string>}>}>
     */
    private function pickListByWarehouse(Collection $orders): array
    {
        $shipmentsByOrder = OrderShipment::query()
            ->with(['lines', 'inventory'])
            ->whereIn('order_id', $orders->modelKeys())
            ->orderBy('id')
            ->get()
            ->groupBy('order_id');

        $picks = [];
        $unassigned = [];

        foreach ($orders as $order) {
            $shipments = $shipmentsByOrder->get($order->id, new EloquentCollection);
            $live = ParcelHandover::live($shipments);
            $stale = ParcelHandover::stale($shipments);
            $stillHere = $this->handover->stillHere($order, $live, $stale);

            if ($stillHere === null) {
                continue;
            }

            $itemsByKey = $order->items->keyBy(static fn ($item): string => $item->product_type.':'.$item->product_id);
            $uncovered = [];

            foreach ($order->items as $item) {
                $key = $item->product_type.':'.$item->product_id;
                $carried = in_array((int) $item->id, $stillHere['items'], true);
                $uncovered[$key] = ($uncovered[$key] ?? 0) + ($carried ? 0 : (int) $item->quantity);
            }

            // A cancelled parcel of a partly refunded order: its goods may be what
            // was refunded. Booked again, they are in a live parcel.
            $covered = $order->payment_status === PaymentStatus::PartiallyRefunded
                ? $live->concat($stale->reject(static fn (OrderShipment $shipment): bool => ShipmentMetadata::isSupersededByReship($shipment, $shipments)))
                : $live;

            foreach ($covered as $shipment) {
                foreach ($shipment->lines as $line) {
                    $key = $line->purchasable_type.':'.$line->purchasable_id;

                    if (array_key_exists($key, $uncovered)) {
                        $uncovered[$key] -= (int) $line->qty;
                    }
                }
            }

            foreach ($stillHere['parcels'] as $shipment) {
                foreach ($shipment->lines as $line) {
                    $key = $line->purchasable_type.':'.$line->purchasable_id;

                    if ($itemsByKey->has($key)) {
                        $picks[] = [$shipment->inventory, $itemsByKey->get($key), (int) $line->qty, (string) $order->number];
                    }
                }
            }

            foreach ($uncovered as $key => $qty) {
                if ($qty > 0) {
                    $unassigned[] = [null, $itemsByKey->get($key), $qty, (string) $order->number];
                }
            }
        }

        $warehouses = [];

        foreach ([...$picks, ...$unassigned] as [$inventory, $item, $qty, $orderNumber]) {
            $group = $inventory?->id ?? 'unassigned';
            $key = $item->product_type.':'.$item->product_id;
            $warehouses[$group] ??= [
                'inventory_id' => $inventory?->id,
                'name' => $inventory !== null ? $inventory->name.' ('.$inventory->code.')' : 'Gudang belum ditentukan',
                'items' => [],
            ];
            $warehouses[$group]['items'][$key] ??= ['name' => (string) $item->name, 'sku' => $item->sku ?: '-', 'qty' => 0, 'orders' => []];
            $warehouses[$group]['items'][$key]['qty'] += $qty;
            $warehouses[$group]['items'][$key]['orders'][] = $orderNumber;
        }

        return array_values(array_map(
            static fn (array $warehouse): array => [...$warehouse, 'items' => array_values($warehouse['items'])],
            $warehouses,
        ));
    }

    /**
     * @return list<int>
     */
    private function parseOrderIds(Request $request): array
    {
        $raw = $request->input('orders', '');
        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_slice(
            array_values(array_unique(array_filter(array_map('intval', $parts), static fn (int $id): bool => $id > 0))),
            0,
            100,
        );
    }
}
