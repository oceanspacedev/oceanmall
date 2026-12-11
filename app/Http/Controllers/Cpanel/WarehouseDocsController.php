<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cpanel;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Http\Controllers\Controller;
use App\Models\OrderShipment;
use App\Shipping\ShipmentMetadata;
use App\Support\OrderPaymentType;
use App\Support\OrderShipmentOpsPresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Shopper\Core\Models\Order;

/**
 * Warehouse printable pick-list, packing slip, and bulk thermal labels under /cpanel.
 */
final class WarehouseDocsController extends Controller
{
    public function pickList(Request $request): View
    {
        Gate::authorize('print-shipment-label');

        [$orders, $skipped] = Order::query()
            ->with(['items', 'shippingAddress', 'customer', 'paymentMethod'])
            ->whereIn('id', $this->parseOrderIds($request))
            ->orderBy('id')
            ->get()
            ->partition(static fn (Order $order): bool => OrderPaymentType::canFulfill($order));

        return view('shopper.shipping.pick-list', [
            'orders' => $orders,
            'skipped' => $skipped,
            'warehouses' => $this->pickListByWarehouse($orders),
            'generatedAt' => now(),
        ]);
    }

    public function packingSlip(Order $order, OrderShipmentOpsPresenter $presenter): View
    {
        Gate::authorize('print-shipment-label', $order);

        $order->loadMissing(['items', 'shippingAddress', 'customer']);

        return view('shopper.shipping.packing-slip', [
            'order' => $order,
            'shipments' => $presenter->shipments($order),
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

        return view('shopper.shipping.bulk-labels', [
            'labels' => $labels,
        ]);
    }

    /**
     * Goods to pick, per warehouse holding the order's live parcels (not
     * cancelled, not replaced by a reship). Goods no live parcel covers are
     * listed under "Gudang belum ditentukan".
     *
     * @param  Collection<int, Order>  $orders
     * @return list<array{name: string, items: list<array{name: string, sku: string, qty: int, orders: list<string>}>}>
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
            $shipments = $shipmentsByOrder->get($order->id, collect());
            $itemsByKey = $order->items->keyBy(static fn ($item): string => $item->product_type.':'.$item->product_id);
            $unpicked = $itemsByKey->map(static fn ($item): int => (int) $item->quantity)->all();

            foreach ($shipments as $shipment) {
                if (strtolower(trim((string) $shipment->status)) === NormalizeShipmentStatus::CANCELLED
                    || ShipmentMetadata::isSupersededByReship($shipment, $shipments)) {
                    continue;
                }

                $warehouse = $shipment->inventory?->name ?? 'Gudang #'.$shipment->inventory_id;

                foreach ($shipment->lines as $line) {
                    $key = $line->purchasable_type.':'.$line->purchasable_id;

                    if ($itemsByKey->has($key)) {
                        $picks[] = [$warehouse, $itemsByKey->get($key), (int) $line->qty, (string) $order->number];
                        $unpicked[$key] -= (int) $line->qty;
                    }
                }
            }

            foreach ($unpicked as $key => $qty) {
                if ($qty > 0) {
                    $unassigned[] = ['Gudang belum ditentukan', $itemsByKey->get($key), $qty, (string) $order->number];
                }
            }
        }

        $warehouses = [];

        foreach ([...$picks, ...$unassigned] as [$warehouse, $item, $qty, $orderNumber]) {
            $key = $item->product_type.':'.$item->product_id;
            $warehouses[$warehouse][$key] ??= ['name' => (string) $item->name, 'sku' => $item->sku ?: '-', 'qty' => 0, 'orders' => []];
            $warehouses[$warehouse][$key]['qty'] += $qty;
            $warehouses[$warehouse][$key]['orders'][] = $orderNumber;
        }

        return array_map(
            static fn (string $name, array $items): array => ['name' => $name, 'items' => array_values($items)],
            array_keys($warehouses),
            array_values($warehouses),
        );
    }

    /**
     * @return list<int>
     */
    private function parseOrderIds(Request $request): array
    {
        $raw = $request->input('orders', '');
        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_values(array_unique(array_filter(array_map('intval', $parts), static fn (int $id): bool => $id > 0)));
    }
}
