<?php

declare(strict_types=1);

namespace App\Stock;

use App\Models\BundleComponent;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;

/**
 * What bundles consist of, for people to read: product pages, orders, pick
 * lists and the admin. A fixed number of queries for any number of SKUs.
 */
final class BundleContents
{
    /**
     * The contents as staff linked them now; no entry for a SKU that is no
     * bundle.
     *
     * @param  string  $type  Morph alias of the SKUs: "product" or "variant"
     * @param  iterable<int>  $ids
     * @return array<int, non-empty-list<BundleItem>> SKU id => contents
     */
    public static function now(string $type, iterable $ids): array
    {
        $ids = collect($ids)->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $rows = BundleComponent::query()
            ->where('bundle_type', $type)
            ->whereIn('bundle_id', $ids)
            ->orderBy('id')
            ->get()
            ->map(static fn (BundleComponent $row): array => [
                'group' => $row->bundle_id,
                'bundle' => $type.':'.$row->bundle_id,
                'type' => $row->component_type,
                'id' => $row->component_id,
                'quantity' => $row->quantity,
            ]);

        return self::named($rows);
    }

    /**
     * The contents each order's bundles were sold with, whatever staff
     * linked since: read from the stock the order took from the components.
     *
     * @param  iterable<int>  $orderIds
     * @return array<int, array<string, non-empty-list<BundleItem>>> order id => "type:id" of the sold SKU => contents
     */
    public static function ofOrders(iterable $orderIds): array
    {
        $orderIds = collect($orderIds)->unique()->values();

        if ($orderIds->isEmpty()) {
            return [];
        }

        $rows = InventoryHistory::query()
            ->toBase()
            ->where('reference_type', (new Order)->getMorphClass())
            ->whereIn('reference_id', $orderIds)
            ->whereNotNull('bundle_id')
            ->orderBy('id')
            ->get(['reference_id', 'stockable_type', 'stockable_id', 'quantity', 'bundle_type', 'bundle_id', 'bundle_units'])
            ->unique(static fn (object $row): string => implode(':', [$row->reference_id, $row->bundle_type, $row->bundle_id, $row->stockable_type, $row->stockable_id]))
            ->map(static fn (object $row): array => [
                'group' => $row->reference_id.'|'.$row->bundle_type.':'.$row->bundle_id,
                'bundle' => $row->bundle_type.':'.$row->bundle_id,
                'type' => (string) $row->stockable_type,
                'id' => (int) $row->stockable_id,
                'quantity' => intdiv((int) $row->quantity, (int) $row->bundle_units),
            ]);

        $contents = [];

        foreach (self::named($rows) as $group => $items) {
            [$orderId, $bundle] = explode('|', (string) $group);
            $contents[(int) $orderId][$bundle] = $items;
        }

        return $contents;
    }

    /**
     * Whether the SKU only shares another SKU's stock (one component, once):
     * the same item under two SKUs, so there are no contents to show a buyer.
     *
     * @param  list<BundleItem>  $items
     */
    public static function isSameItem(array $items): bool
    {
        return count($items) === 1 && $items[0]->quantity === 1;
    }

    /**
     * @param  Collection<int, array{group: int|string, bundle: string, type: string, id: int, quantity: int}>  $rows
     * @return array<int|string, non-empty-list<BundleItem>>
     */
    private static function named(Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $bundleVariants = $rows->pluck('bundle')
            ->filter(static fn (string $key): bool => str_starts_with($key, 'variant:'))
            ->map(static fn (string $key): int => (int) substr($key, 8));
        $variants = ProductVariant::query()
            ->withoutEagerLoads()
            ->with('product:id,name')
            ->whereKey($rows->where('type', 'variant')->pluck('id')->merge($bundleVariants)->unique()->values())
            ->get(['id', 'name', 'sku', 'product_id'])
            ->keyBy('id');
        $products = Product::query()
            ->withTrashed()
            ->withoutEagerLoads()
            ->whereKey($rows->where('type', 'product')->pluck('id')->unique()->values())
            ->get(['id', 'name', 'sku'])
            ->keyBy('id');

        return $rows
            ->groupBy('group')
            ->map(static fn (Collection $items): array => $items->map(static function (array $row) use ($variants, $products): BundleItem {
                $sku = $row['type'] === 'variant' ? $variants->get($row['id']) : $products->get($row['id']);
                $name = (string) $sku?->name;

                // A variant of the bundle's own product needs no product name: the page already says it.
                if ($sku instanceof ProductVariant) {
                    $bundle = str_starts_with($row['bundle'], 'variant:') ? $variants->get((int) substr($row['bundle'], 8)) : null;
                    $name = $bundle?->product_id === $sku->product_id ? $name : $sku->product?->name.' / '.$name;
                }

                return new BundleItem($row['type'], $row['id'], $sku === null ? 'Barang yang sudah dihapus' : $name, $sku?->sku, $row['quantity']);
            })->values()->all())
            ->all();
    }
}
