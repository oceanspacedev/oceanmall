<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Stock\StockLevels;
use App\Stock\StockRecipe;
use App\Stock\StockRecipes;
use Shopper\Core\Enum\ProductType;

/**
 * Which products of a list nobody can order now, by the rule of the product
 * page: no stock in any variant (or in the product itself without variants),
 * and neither sold on backorder nor virtual. A bundle that misses a component
 * is not sold on backorder (StockLevels::incomplete()).
 */
final class SoldOut
{
    /**
     * Four queries for the whole list, whatever columns it was loaded with;
     * a list with bundles adds two for each kind of SKU (product, variant)
     * they hold, which ask whether those still exist.
     *
     * @param  iterable<Product>  $products
     * @return array<int, bool> Product id => sold out
     */
    public static function among(iterable $products): array
    {
        $ids = collect($products)->map(static fn (Product $product): int => (int) $product->id)->unique()->values()->all();

        if ($ids === []) {
            return [];
        }

        $rows = Product::query()->withoutEagerLoads()->whereKey($ids)->get(['id', 'type', 'allow_backorder']);
        $variants = ProductVariant::query()->withoutEagerLoads()->whereIn('product_id', $ids)->get(['id', 'product_id', 'allow_backorder'])->groupBy('product_id');
        $productType = (new Product)->getMorphClass();
        $variantType = (new ProductVariant)->getMorphClass();

        // Products by their own stock, variants by theirs: a bundle's is what its components make up.
        $recipes = StockRecipes::forKeys([
            ...array_map(static fn (int $id): string => StockRecipe::key($productType, $id), $ids),
            ...$variants->flatten()->map(static fn (ProductVariant $variant): string => StockRecipe::key($variantType, (int) $variant->id))->all(),
        ]);
        $stock = StockLevels::totals($recipes);
        $incomplete = StockLevels::incomplete($recipes);

        return $rows->mapWithKeys(static function (Product $product) use ($variants, $stock, $incomplete, $productType, $variantType): array {
            $own = $variants->get($product->id);
            $key = $productType.':'.$product->id;
            $available = $product->type === ProductType::Virtual
                || ($own === null
                    ? ($product->allow_backorder && ! isset($incomplete[$key])) || ($stock[$key] ?? 0) > 0 || ! $product->tracksInventory()
                    : $own->contains(static function (ProductVariant $variant) use ($product, $stock, $incomplete, $variantType): bool {
                        $key = $variantType.':'.$variant->id;

                        return (($variant->allow_backorder || $product->allow_backorder) && ! isset($incomplete[$key])) || ($stock[$key] ?? 0) > 0;
                    }));

            return [(int) $product->id => ! $available];
        })->all();
    }
}
