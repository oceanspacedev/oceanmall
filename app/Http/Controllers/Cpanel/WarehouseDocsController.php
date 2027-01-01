<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cpanel;

use App\Http\Controllers\Controller;
use App\Models\OrderShipment;
use App\Models\ProductVariant;
use App\Shipping\ParcelHandover;
use App\Shipping\ShipmentMetadata;
use App\Stock\BundleContents;
use App\Stock\BundleItem;
use App\Stock\StockRecipe;
use App\Support\BulkShipmentLabels;
use App\Support\BundleContentsText;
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
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;

/**
 * Warehouse printable pick-list, packing slip, and bulk thermal labels under /cpanel.
 */
final class WarehouseDocsController extends Controller
{
    /** One document holds at most this many orders; the lists refuse to print more at once. */
    public const int MAX_ORDERS = 100;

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
        $contents = $this->contentsByItem($order);

        if ($request->boolean('download')) {
            $safeNumber = preg_replace('/[^A-Za-z0-9._-]+/', '-', trim((string) $order->number)) ?: (string) $order->id;

            return response(
                OrderDocumentPdf::packingSlip($order, $shipments, $contents),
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
            'contents' => $contents,
        ]);
    }

    /**
     * What the packer puts in for each bundle line, as the order was sold:
     * per bundle, with the total for the line's units beside it, as the pick
     * list words it (BundleContentsText).
     *
     * @return array<int, list<string>> order item id => contents
     */
    private function contentsByItem(Order $order): array
    {
        $contents = BundleContents::ofOrders([$order->id])[$order->id] ?? [];

        return $order->items
            ->filter(static fn ($item): bool => isset($contents[StockRecipe::key((string) $item->product_type, (int) $item->product_id)]))
            ->mapWithKeys(static fn ($item): array => [
                $item->id => BundleContentsText::lines($contents[StockRecipe::key((string) $item->product_type, (int) $item->product_id)], (int) $item->quantity),
            ])
            ->all();
    }

    public function bulkLabels(Request $request, BulkShipmentLabels $bulkLabels): View|Response
    {
        Gate::authorize('print-shipment-label');

        $ids = $this->parseOrderIds($request);
        $orders = Order::query()
            ->with(['items', 'shippingAddress', 'customer'])
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get();

        ['labels' => $labels, 'refusal' => $refusal] = $bulkLabels->handle($orders);

        if ($refusal !== null) {
            $primaryOrder = $orders->count() === 1 ? $orders->first() : null;

            return response()->view('shopper.shipping.label-error', [
                'order' => $primaryOrder,
                'message' => $refusal,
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
     * carried. Those of a cancelled parcel stand apart once part of the order
     * was refunded: they may be what was refunded, or still have to ship.
     *
     * A bundle is picked as its components, added to the same SKU picked for
     * other orders, and listed again under "bundles": how many to assemble,
     * from what (per bundle, with the total beside it) and for which orders. All of it is read from
     * what each order was sold with (BundleContents::ofOrders()), so an order
     * placed before its SKU became a bundle picks that SKU itself.
     *
     * @param  Collection<int, Order>  $orders
     * @return list<array{inventory_id: int|null, name: string, items: list<array{name: string, sku: string, qty: int, orders: list<string>}>, bundles: list<array{name: string, sku: string, qty: int, contents: list<string>, orders: list<string>}>}>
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

            foreach ($live as $shipment) {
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
                        $picks[] = [$shipment->inventory, $itemsByKey->get($key), (int) $line->qty, $order];
                    }
                }
            }

            $cancelled = $order->payment_status === PaymentStatus::PartiallyRefunded
                ? $stale->reject(static fn (OrderShipment $shipment): bool => ShipmentMetadata::isSupersededByReship($shipment, $shipments))
                    ->flatMap(static fn (OrderShipment $shipment): Collection => $shipment->lines)
                    ->groupBy(static fn ($line): string => $line->purchasable_type.':'.$line->purchasable_id)
                    ->map(static fn (Collection $lines): int => (int) $lines->sum('qty'))
                : collect();

            foreach ($uncovered as $key => $qty) {
                $check = min(max(0, $qty), (int) $cancelled->get($key, 0));

                foreach (['check' => $check, 'unassigned' => $qty - $check] as $group => $units) {
                    if ($units > 0) {
                        $unassigned[] = [$group, $itemsByKey->get($key), $units, $order];
                    }
                }
            }
        }

        $contents = BundleContents::ofOrders($orders->modelKeys());
        $shelfNames = $this->shelfNames($contents);
        $warehouses = [];

        foreach ([...$picks, ...$unassigned] as [$place, $item, $qty, $order]) {
            $inventory = $place instanceof Inventory ? $place : null;
            $group = $inventory?->id ?? (is_string($place) ? $place : 'unassigned');
            $key = $item->product_type.':'.$item->product_id;
            $number = (string) $order->number;
            $warehouses[$group] ??= [
                'inventory_id' => $inventory?->id,
                'name' => match (true) {
                    $inventory !== null => $inventory->name.' ('.$inventory->code.')',
                    $group === 'check' => 'Paket dibatalkan, pesanan direfund sebagian: cek dulu apakah masih dikirim',
                    default => 'Gudang belum ditentukan',
                },
                'items' => [],
                'bundles' => [],
            ];
            $bundle = $contents[$order->id][$key] ?? null;

            // The picker takes what is on the shelf: a bundle's components, as many as its units hold.
            $shelf = $bundle === null
                ? [[$key, (string) $item->name, $item->sku, $qty]]
                : array_map(static fn (BundleItem $component): array => [
                    $component->type.':'.$component->id,
                    $shelfNames[$component->type.':'.$component->id] ?? $component->name,
                    $component->sku,
                    $qty * $component->quantity,
                ], $bundle);

            foreach ($shelf as [$shelfKey, $name, $sku, $units]) {
                $warehouses[$group]['items'][$shelfKey] ??= ['name' => $name, 'sku' => $sku ?: '-', 'qty' => 0, 'orders' => []];
                $warehouses[$group]['items'][$shelfKey]['qty'] += $units;
                $warehouses[$group]['items'][$shelfKey]['orders'][] = $number;
            }

            if ($bundle === null || BundleContents::isSameItem($bundle)) {
                continue;
            }

            // A bundle whose contents changed between two orders is assembled apart.
            $recipe = $key.'='.implode(',', array_map(static fn (BundleItem $component): string => $component->type.':'.$component->id.'x'.$component->quantity, $bundle));
            $warehouses[$group]['bundles'][$recipe] ??= [
                'name' => (string) $item->name,
                'sku' => $item->sku ?: '-',
                'qty' => 0,
                'contents' => $bundle,
                'orders' => [],
            ];
            $warehouses[$group]['bundles'][$recipe]['qty'] += $qty;
            $warehouses[$group]['bundles'][$recipe]['orders'][] = $number;
        }

        // Worded once every order is counted: per bundle, with the total to assemble beside it.
        return array_values(array_map(
            static fn (array $warehouse): array => [
                ...$warehouse,
                'items' => array_values($warehouse['items']),
                'bundles' => array_values(array_map(static fn (array $bundle): array => [
                    ...$bundle,
                    'contents' => BundleContentsText::lines($bundle['contents'], $bundle['qty']),
                ], $warehouse['bundles'])),
            ],
            $warehouses,
        ));
    }

    /**
     * The name a picker finds a component under on the shelf, as an order
     * line of it reads ("Product / Variant"). The contents leave out the
     * product name of a variant of the bundle's own listing.
     *
     * @param  array<int, array<string, list<BundleItem>>>  $contents
     * @return array<string, string> "variant:id" => name
     */
    private function shelfNames(array $contents): array
    {
        $variantIds = collect($contents)->flatten()
            ->filter(static fn (BundleItem $component): bool => $component->type === 'variant')
            ->map(static fn (BundleItem $component): int => $component->id)
            ->unique()
            ->values();

        if ($variantIds->isEmpty()) {
            return [];
        }

        return ProductVariant::query()
            ->withoutEagerLoads()
            ->with(['product' => static fn ($query) => $query->withTrashed()->withoutEagerLoads()->select(['id', 'name'])])
            ->whereKey($variantIds)
            ->get(['id', 'name', 'product_id'])
            ->mapWithKeys(static fn (ProductVariant $variant): array => [
                'variant:'.$variant->id => filled($variant->product?->name) ? $variant->product->name.' / '.$variant->name : (string) $variant->name,
            ])
            ->all();
    }

    /**
     * @return list<int>
     */
    private function parseOrderIds(Request $request): array
    {
        $raw = $request->input('orders', '');
        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);

        $ids = array_values(array_unique(array_filter(array_map('intval', $parts), static fn (int $id): bool => $id > 0)));

        abort_if(count($ids) > self::MAX_ORDERS, 422, 'Paling banyak '.self::MAX_ORDERS.' pesanan sekali cetak.');

        return $ids;
    }
}
