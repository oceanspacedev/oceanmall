<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Product;
use App\Stock\BundleContents;
use App\Stock\BundleItem;
use Illuminate\Database\Eloquent\Relations\Relation;
use Shopper\Core\Models\Order;

/**
 * `bundle_items` as buyers read it on the web and in /api/v1: each
 * component's name and units per bundle, nothing staff-only. Absent (null)
 * for a SKU that is no bundle or only shares another SKU's stock.
 */
final class BuyerBundleItems
{
    /**
     * @return array{product: list<array{name: string, quantity: int}>|null, variants: array<int, list<array{name: string, quantity: int}>>}
     */
    public static function ofProduct(Product $product): array
    {
        if ($product->variants->isNotEmpty()) {
            return ['product' => null, 'variants' => self::shown(BundleContents::now('variant', $product->variants->modelKeys()))];
        }

        return ['product' => self::shown(BundleContents::now('product', [$product->getKey()]))[$product->getKey()] ?? null, 'variants' => []];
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
