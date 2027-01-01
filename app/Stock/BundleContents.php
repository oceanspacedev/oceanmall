<?php

declare(strict_types=1);

namespace App\Stock;

use App\Models\BundleComponent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\CheckoutAllocationContext;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Shopper\Core\Models\OrderItem;

/**
 * What bundles consist of, for people to read: product pages, orders, pick
 * lists and the admin. A fixed number of queries for any number of SKUs.
 *
 * Names are composed when the contents are read from the links (now()): a
 * variant of the bundle's own product without the product name, any other
 * variant as "Product / Variant". An order item stores what now() gave when
 * it was sold (COLUMN), so an order reads the names and SKUs it was sold
 * with, also of SKUs renamed or deleted since.
 */
final class BundleContents
{
    /**
     * The order item column with what the line was made of when it was sold:
     * a JSON list of BundleItem::toArray(); null when the SKU was sold as
     * itself. It is also the order's recipe for the SKU (StockRecipes).
     */
    public const string COLUMN = 'bundle_contents';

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
     * linked, renamed or deleted since: read from the order items (COLUMN).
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

        $contents = [];

        OrderItem::query()
            ->toBase()
            ->whereIn('order_id', $orderIds)
            ->whereNotNull(self::COLUMN)
            ->orderBy('id')
            ->get(['order_id', 'product_type', 'product_id', self::COLUMN])
            ->each(static function (object $row) use (&$contents): void {
                $items = self::stored($row->{self::COLUMN});

                if ($items !== null && $items !== []) {
                    $contents[(int) $row->order_id][StockRecipe::key((string) $row->product_type, (int) $row->product_id)] ??= $items;
                }
            });

        return $contents;
    }

    /**
     * Writes on a new order item what its SKU is made of now, unless the item
     * names it already. Shopper creates the item inside the order's
     * transaction, which holds the SKU and its components (StockLock), right
     * before it reserves the item's stock: the item and its stock rows agree.
     * The contents come from the held recipes (CheckoutAllocationContext),
     * read once for the whole order.
     */
    public static function stamp(OrderItem $item): void
    {
        if (array_key_exists(self::COLUMN, $item->getAttributes())) {
            $given = $item->getAttribute(self::COLUMN);

            if (is_array($given)) {
                $item->setAttribute(self::COLUMN, self::column(array_map(
                    static fn (BundleItem|array $component): BundleItem => $component instanceof BundleItem ? $component : BundleItem::fromArray($component),
                    array_values($given),
                )));
            }

            return;
        }

        $id = (int) $item->getAttribute('product_id');
        $type = Relation::getMorphAlias((string) $item->getAttribute('product_type'));
        $context = resolve(CheckoutAllocationContext::class);
        $items = $context->writes((int) $item->getAttribute('order_id'), StockRecipe::key($type, $id))
            ? $context->contents(StockRecipe::key($type, $id))
            : self::now($type, [$id])[$id] ?? null;

        $item->setAttribute(self::COLUMN, $items === null ? null : self::column($items));
    }

    /**
     * An order item's COLUMN as read from the database.
     *
     * @return list<BundleItem>|null null: the SKU was sold as itself
     */
    public static function stored(mixed $column): ?array
    {
        $rows = is_string($column) ? json_decode($column, true) : $column;

        if (! is_array($rows)) {
            return null;
        }

        return array_values(array_map(
            static fn (array $row): BundleItem => BundleItem::fromArray($row),
            array_filter($rows, is_array(...)),
        ));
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

    /** @param  list<BundleItem>  $items */
    private static function column(array $items): string
    {
        return json_encode(array_map(static fn (BundleItem $item): array => $item->toArray(), $items), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Contents named as now() names them, also for links not stored (an
     * import's summary): rows of one group make one list.
     *
     * @param  Collection<int, array{group: int|string, bundle: string, type: string, id: int, quantity: int}>  $rows  bundle: "type:id" of the bundle the row belongs to
     * @return array<int|string, non-empty-list<BundleItem>>
     */
    public static function named(Collection $rows): array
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
