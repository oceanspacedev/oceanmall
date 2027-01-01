<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Product;
use App\Stock\BundleContents;
use App\Stock\BundleItem;
use App\Stock\StockLevels;
use App\Stock\StockRecipe;
use Illuminate\Database\Eloquent\Relations\Relation;
use Shopper\Core\Models\Order;

/**
 * `bundle_items` as buyers read it on the web and in /api/v1: each
 * component's name and units per bundle, nothing staff-only. Absent (null)
 * for a SKU that is no bundle or only shares another SKU's stock.
 */
final class BuyerBundleItems
{
    /** What a buyer reads for a part the store does not sell now (StockLevels::sellable()). */
    public const string UNAVAILABLE = 'Barang yang tidak tersedia';

    /**
     * What each bundle holds now, named for a buyer (forBuyer()).
     *
     * @return array{product: list<array{name: string, quantity: int}>|null, variants: array<int, list<array{name: string, quantity: int}>>}
     */
    public static function ofProduct(Product $product): array
    {
        $bundles = self::forBuyer(self::contents($product));

        return $product->variants->isNotEmpty()
            ? ['product' => null, 'variants' => $bundles]
            : ['product' => $bundles[$product->getKey()] ?? null, 'variants' => []];
    }

    /**
     * What each bundle among the product's SKUs holds now, every part under
     * its own name: the product's variants, or the product itself when it
     * has none. What a page may cache; only forBuyer() says what a buyer
     * reads.
     *
     * @return array<int, list<array{type: string, id: int, name: string, sku: string|null, quantity: int}>> SKU id => contents
     */
    public static function contents(Product $product): array
    {
        $contents = $product->variants->isNotEmpty()
            ? BundleContents::now('variant', $product->variants->modelKeys())
            : BundleContents::now('product', [$product->getKey()]);

        return array_map(static fn (array $items): array => array_map(static fn (BundleItem $item): array => $item->toArray(), $items), $contents);
    }

    /**
     * Contents as a buyer reads them, against the store as it is now, also
     * when they were cached before: a part a buyer cannot be sold (deleted,
     * hidden or not yet published) is not named, as its bundle is sold out
     * and the name of a product the store does not show stays unshown.
     *
     * @param  array<int, list<array<string, mixed>>>  $contents  contents()
     * @return array<int, list<array{name: string, quantity: int}>>
     */
    public static function forBuyer(array $contents): array
    {
        return self::shown(self::sold(array_map(static fn (array $items): array => array_map(BundleItem::fromArray(...), $items), $contents)));
    }

    /**
     * What each item of the order was sold with, whatever its SKU holds now.
     *
     * @return array<int, list<array{name: string, quantity: int}>> order item id => contents
     */
    public static function ofOrder(Order $order): array
    {
        $sold = self::shown(BundleContents::ofOrders([$order->getKey()])[$order->getKey()] ?? []);
        $contents = [];

        foreach ($order->items as $item) {
            $type = Relation::getMorphAlias((string) $item->product_type);

            if (isset($sold[$type.':'.$item->product_id])) {
                $contents[(int) $item->id] = $sold[$type.':'.$item->product_id];
            }
        }

        return $contents;
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, list<BundleItem>>  $contents
     * @return array<TKey, list<BundleItem>> each part a buyer cannot be sold named UNAVAILABLE
     */
    private static function sold(array $contents): array
    {
        $units = [];

        foreach ($contents as $items) {
            foreach ($items as $item) {
                $units[StockRecipe::key($item->type, $item->id)] = true;
            }
        }

        $sellable = $units === [] ? [] : StockLevels::sellable(array_keys($units));

        return array_map(static fn (array $items): array => array_map(
            static fn (BundleItem $item): BundleItem => isset($sellable[StockRecipe::key($item->type, $item->id)])
                ? $item
                : new BundleItem($item->type, $item->id, self::UNAVAILABLE, null, $item->quantity),
            $items,
        ), $contents);
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, list<BundleItem>>  $contents
     * @return array<TKey, list<array{name: string, quantity: int}>>
     */
    private static function shown(array $contents): array
    {
        return array_map(
            static fn (array $items): array => array_map(static fn (BundleItem $item): array => $item->toBuyer(), $items),
            array_filter($contents, static fn (array $items): bool => ! BundleContents::isSameItem($items)),
        );
    }
}
