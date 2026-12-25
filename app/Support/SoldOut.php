<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Product;
use App\Models\ProductVariant;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\InventoryHistory;

/**
 * Which products of a list nobody can order now, by the rule of the product
 * page: no stock in any variant (or in the product itself without variants),
 * and neither sold on backorder nor virtual.
 */
final class SoldOut
{
    /**
     * Three queries for the whole list, whatever columns it was loaded with.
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

        $stock = InventoryHistory::query()
            ->toBase()
            ->selectRaw('stockable_type, stockable_id, SUM(quantity) as aggregate')
            ->where('created_at', '<=', now())
            ->where(static fn ($query) => $query
                ->where(static fn ($own) => $own->where('stockable_type', $productType)->whereIn('stockable_id', $ids))
                ->orWhere(static fn ($own) => $own->where('stockable_type', $variantType)->whereIn('stockable_id', $variants->flatten()->pluck('id'))))
            ->groupBy('stockable_type', 'stockable_id')
            ->get()
            ->mapWithKeys(static fn (object $row): array => [$row->stockable_type.':'.$row->stockable_id => (int) $row->aggregate]);

        return $rows->mapWithKeys(static function (Product $product) use ($variants, $stock, $productType, $variantType): array {
            $own = $variants->get($product->id);
            $available = $product->allow_backorder
                || $product->type === ProductType::Virtual
                || ($own === null
                    ? ($stock[$productType.':'.$product->id] ?? 0) > 0 || ! $product->tracksInventory()
                    : $own->contains(static fn (ProductVariant $variant): bool => $variant->allow_backorder || ($stock[$variantType.':'.$variant->id] ?? 0) > 0));

            return [(int) $product->id => ! $available];
        })->all();
    }
}
