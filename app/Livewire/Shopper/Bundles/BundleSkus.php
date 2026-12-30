<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Bundles;

use App\Models\BundleComponent;
use App\Models\Price;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Stock\StockLevels;
use App\Stock\StockRecipe;
use Illuminate\Database\Eloquent\Builder;

/**
 * The SKUs staff link on the Bundle page: a variant, or a product without
 * variants (a product with variants sells its variants). A form names one
 * as "type:id", the morph alias and the id ("variant:12").
 */
final class BundleSkus
{
    private const int RESULTS = 50;

    public static function key(Product|ProductVariant $sku): string
    {
        return $sku->getMorphClass().':'.$sku->getKey();
    }

    /** @return array{type: 'product'|'variant', id: int}|null */
    public static function parse(mixed $key): ?array
    {
        if (! is_string($key) || preg_match('/^(product|variant):([1-9]\d{0,17})$/', $key, $match) !== 1) {
            return null;
        }

        return ['type' => $match[1], 'id' => (int) $match[2]];
    }

    /**
     * @param  bool  $trashed  Also a variant whose product is in the trash (a bundle staff unlink)
     */
    public static function find(mixed $key, bool $trashed = false): Product|ProductVariant|null
    {
        $parsed = self::parse($key);

        return match ($parsed['type'] ?? null) {
            'variant' => $trashed
                ? ProductVariant::query()->withoutEagerLoads()->with(['product' => static fn ($product) => $product->withTrashed()->select(['id', 'name', 'deleted_at'])])->find($parsed['id'])
                : self::variants()->find($parsed['id']),
            'product' => self::products()->find($parsed['id']),
            default => null,
        };
    }

    /**
     * SKUs whose name, product name or SKU holds every typed word.
     *
     * @return array<string, string> "type:id" => label
     */
    public static function search(string $text, bool $exceptBundles = false): array
    {
        $words = preg_split('/\s+/u', mb_strtolower(trim($text)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === []) {
            return [];
        }

        $variants = self::variants();
        $products = self::products();

        foreach (array_slice($words, 0, 8) as $word) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word).'%';
            $like = static fn (Builder $query, string $column): Builder => $query->whereRaw('lower('.$query->qualifyColumn($column).") like ? escape '!'", [$pattern]);

            $variants->where(static fn (Builder $any): Builder => $like($any, 'name')
                ->orWhere(static fn (Builder $sku): Builder => $like($sku, 'sku'))
                ->orWhereHas('product', static fn (Builder $product): Builder => $like($product, 'name')));
            $products->where(static fn (Builder $any): Builder => $like($any, 'name')
                ->orWhere(static fn (Builder $sku): Builder => $like($sku, 'sku')));
        }

        if ($exceptBundles) {
            foreach ([$variants, $products] as $query) {
                $query->whereNotExists(static fn ($bundle) => $bundle->from('bundle_components')
                    ->where('bundle_components.bundle_type', $query->getModel()->getMorphClass())
                    ->whereColumn('bundle_components.bundle_id', $query->qualifyColumn('id')));
            }
        }

        $found = $variants->limit(self::RESULTS)->get()
            ->concat($products->limit(self::RESULTS)->get())
            ->sortBy(static fn (Product|ProductVariant $sku): string => mb_strtolower(self::name($sku)))
            ->take(self::RESULTS);

        $bundles = $exceptBundles ? [] : self::bundleKeys($found->all());

        return $found
            ->mapWithKeys(static fn (Product|ProductVariant $sku): array => [
                self::key($sku) => self::label($sku).(isset($bundles[self::key($sku)]) ? ' · bundle' : ''),
            ])
            ->all();
    }

    public static function labelOf(mixed $key): ?string
    {
        $sku = self::find($key);

        return $sku === null ? null : self::label($sku);
    }

    /** "Set iPhone 17 / Case Clear · SET-19" */
    public static function label(Product|ProductVariant $sku): string
    {
        return self::name($sku).(filled($sku->sku) ? ' · '.$sku->sku : '');
    }

    /** A variant with its product's name: variants of two products are often both called "Hitam". */
    public static function name(Product|ProductVariant $sku): string
    {
        return $sku instanceof ProductVariant
            ? trim($sku->product?->name.' / '.$sku->name, ' /')
            : (string) $sku->name;
    }

    /**
     * What saving the SKU as a bundle clears of its own ledger: its units in
     * each warehouse above zero (SaveBundle).
     */
    public static function ownStock(Product|ProductVariant $sku): int
    {
        return self::ownStocks($sku->getMorphClass(), [(int) $sku->getKey()])[(int) $sku->getKey()] ?? 0;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, int> id => own units a save as a bundle clears, ids with none left out
     */
    public static function ownStocks(string $type, array $ids): array
    {
        $cleared = [];

        foreach (StockLevels::sums(array_map(static fn (int $id): string => StockRecipe::key($type, $id), array_values(array_unique($ids)))) as $key => $warehouses) {
            $units = array_sum(array_filter($warehouses, static fn (int $units): bool => $units > 0));

            if ($units > 0) {
                $cleared[StockRecipe::split($key)[1]] = $units;
            }
        }

        return $cleared;
    }

    /**
     * Selling prices in the store's currency; a SKU without one is left out.
     *
     * @param  list<array{type: string, id: int}>  $skus
     * @return array<string, int> "type:id" => amount
     */
    public static function prices(array $skus): array
    {
        $currencyId = shopper_setting('default_currency_id');
        $byType = collect($skus)->groupBy('type')->map(static fn ($rows): array => $rows->pluck('id')->unique()->values()->all());

        if (! $currencyId || $byType->isEmpty()) {
            return [];
        }

        return Price::query()
            ->toBase()
            ->where('currency_id', $currencyId)
            ->where(static function ($query) use ($byType): void {
                foreach ($byType as $type => $ids) {
                    $query->orWhere(static fn ($priced) => $priced->where('priceable_type', $type)->whereIn('priceable_id', $ids));
                }
            })
            ->orderBy('id')
            ->get(['priceable_type', 'priceable_id', 'amount'])
            ->mapWithKeys(static fn (object $price): array => [$price->priceable_type.':'.$price->priceable_id => (int) $price->amount])
            ->all();
    }

    /** @return Builder<ProductVariant> Variants of products not deleted */
    private static function variants(): Builder
    {
        return ProductVariant::query()
            ->withoutEagerLoads()
            ->with('product:id,name')
            ->whereHas('product');
    }

    /** @return Builder<Product> */
    private static function products(): Builder
    {
        return Product::query()
            ->withoutEagerLoads()
            ->doesntHave('variants');
    }

    /**
     * @param  list<Product|ProductVariant>  $skus
     * @return array<string, true>
     */
    private static function bundleKeys(array $skus): array
    {
        if ($skus === []) {
            return [];
        }

        return BundleComponent::query()
            ->toBase()
            ->where(static function ($query) use ($skus): void {
                foreach (collect($skus)->groupBy(static fn ($sku): string => $sku->getMorphClass()) as $type => $models) {
                    $query->orWhere(static fn ($bundle) => $bundle->where('bundle_type', $type)->whereIn('bundle_id', $models->map->getKey()->all()));
                }
            })
            ->distinct()
            ->get(['bundle_type', 'bundle_id'])
            ->mapWithKeys(static fn (object $row): array => [$row->bundle_type.':'.$row->bundle_id => true])
            ->all();
    }
}
