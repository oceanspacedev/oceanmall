<?php

declare(strict_types=1);

namespace App\Stock;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Carbon;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Product;
use Shopper\Core\Models\ProductVariant;

/**
 * Stock as it stands, read without a lock, for any number of SKUs in a fixed
 * number of queries. A plain SKU's stock is its own ledger sum (below zero
 * when sold on backorder). A bundle's stock in a warehouse is the bundles its
 * components there make up; its total is the sum of those per warehouse,
 * never what the components' totals would make up (a case in one warehouse
 * and its glass in another make no bundle). A bundle with a component a
 * buyer cannot be sold is 0: one that no longer exists (variants are deleted,
 * products trashed, with their variants), or whose product the store does not
 * show (sellable()). That component's own stock is still its ledger sum.
 *
 * Inside a transaction, read only stock whose product and variant rows the
 * transaction holds (StockLock): the read then sees every committed movement
 * of them.
 */
final class StockLevels
{
    /**
     * @param  array<string, StockRecipe>  $recipes  "type:id" => recipe (StockRecipes)
     * @return array<string, int> "type:id" => stock
     */
    public static function totals(array $recipes, DateTimeInterface|string|null $at = null): array
    {
        if ($recipes === []) {
            return [];
        }

        $bundles = array_filter($recipes, static fn (StockRecipe $recipe): bool => $recipe->bundle);

        // A store without bundles reads its ledger sums as Shopper does.
        if ($bundles === []) {
            $sums = self::sums(array_keys($recipes), null, $at, false);

            return array_map(static fn (StockRecipe $recipe): int => array_sum($sums[$recipe->sku] ?? []), $recipes);
        }

        $pool = StockPool::load($recipes, null, $at);

        return array_map($pool->total(...), $recipes);
    }

    /**
     * @param  array<string, StockRecipe>  $recipes
     * @return array<string, int> "type:id" => stock in the warehouse
     */
    public static function in(array $recipes, int $inventoryId, DateTimeInterface|string|null $at = null): array
    {
        if ($recipes === []) {
            return [];
        }

        $pool = StockPool::load($recipes, [$inventoryId], $at);

        return array_map(static fn (StockRecipe $recipe): int => $pool->in($recipe, $inventoryId), $recipes);
    }

    /**
     * The bundles among the recipes that miss a component a buyer can be sold
     * (StockPool::incomplete()): never sold without stock. No query without a
     * bundle, else one per component type.
     *
     * @param  array<string, StockRecipe>  $recipes
     * @return array<string, true> "type:id" of each such bundle
     */
    public static function incomplete(array $recipes): array
    {
        $components = [];

        foreach ($recipes as $recipe) {
            if ($recipe->bundle) {
                $components += $recipe->units;
            }
        }

        if ($components === []) {
            return [];
        }

        $sellable = self::sellable(array_keys($components));
        $incomplete = [];

        foreach ($recipes as $key => $recipe) {
            if ($recipe->bundle && array_diff_key($recipe->units, $sellable) !== []) {
                $incomplete[$key] = true;
            }
        }

        return $incomplete;
    }

    /**
     * Own ledger sums of stock units, per warehouse; a component that no
     * longer exists is left out.
     *
     * @param  list<string>  $units  "type:id"
     * @param  list<int>|null  $inventoryIds  null = every warehouse
     * @param  bool  $perWarehouse  false = one sum per unit, under warehouse 0
     * @return array<string, array<int, int>> "type:id" => warehouse id => units
     */
    public static function sums(array $units, ?array $inventoryIds = null, DateTimeInterface|string|null $at = null, bool $perWarehouse = true): array
    {
        $byType = [];

        foreach ($units as $unit) {
            [$type, $id] = StockRecipe::split($unit);
            $byType[$type][$id] = $id;
        }

        if ($byType === [] || $inventoryIds === []) {
            return [];
        }

        $at = $at instanceof DateTimeInterface ? $at : ($at === null ? Carbon::now() : Carbon::parse($at));
        $columns = $perWarehouse ? ['stockable_type', 'stockable_id', 'inventory_id'] : ['stockable_type', 'stockable_id'];
        $sums = [];

        InventoryHistory::query()
            ->toBase()
            ->select($columns)
            ->selectRaw('SUM(quantity) as aggregate')
            ->where('created_at', '<=', $at->format('Y-m-d H:i:s'))
            ->when($inventoryIds !== null, static fn ($query) => $query->whereIn('inventory_id', $inventoryIds))
            ->where(static function ($query) use ($byType): void {
                foreach ($byType as $type => $ids) {
                    $query->orWhere(static fn ($own) => $own->where('stockable_type', $type)->whereIn('stockable_id', array_values($ids)));
                }
            })
            ->groupBy($columns)
            ->get()
            ->each(static function (object $row) use (&$sums, $perWarehouse): void {
                $sums[StockRecipe::key((string) $row->stockable_type, (int) $row->stockable_id)][$perWarehouse ? (int) $row->inventory_id : 0] = (int) $row->aggregate;
            });

        return $sums;
    }

    /**
     * The units that exist: a product not trashed, a variant not deleted
     * whose product is not trashed (staff cannot open it to count its stock).
     *
     * @param  list<string>  $units  "type:id"
     * @param  bool  $trashed  Whether a trashed product, and a variant of one, counts (staff may restore it)
     * @return array<string, true>
     */
    public static function existing(array $units, bool $trashed = false): array
    {
        return self::found($units, $trashed, published: false);
    }

    /**
     * The units a buyer can be sold inside a bundle: they exist (existing())
     * and their product is published to the second, as Product::isPublished()
     * and an order's line check read it (Shopper's scopePublish() compares
     * the date only, so it sells a part scheduled for later today). A part
     * staff hid or scheduled for later makes its bundle unsellable, as a
     * deleted one does; it is still a product, so an order placed before
     * moves its stock (existing(), StockMovements).
     *
     * @param  list<string>  $units  "type:id"
     * @return array<string, true>
     */
    public static function sellable(array $units): array
    {
        return self::found($units, trashed: false, published: true);
    }

    /**
     * @param  list<string>  $units  "type:id"
     * @return array<string, true>
     */
    private static function found(array $units, bool $trashed, bool $published): array
    {
        $byType = [];

        foreach ($units as $unit) {
            [$type, $id] = StockRecipe::split($unit);
            $byType[$type][$id] = $id;
        }

        $found = [];

        foreach ($byType as $type => $ids) {
            $class = Relation::getMorphedModel($type) ?? $type;

            if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                continue;
            }

            /** @var Model $model */
            $model = new $class;

            $query = $model->newQuery()->withoutEagerLoads();

            if ($trashed) {
                $query->withoutGlobalScope(SoftDeletingScope::class);
            } elseif ($model instanceof ProductVariant) {
                $query->whereHas('product', $published ? self::published(...) : null);
            } elseif ($published && $model instanceof Product) {
                self::published($query);
            }

            foreach ($query->whereKey(array_values($ids))->pluck($model->getKeyName()) as $id) {
                $found[StockRecipe::key($type, (int) $id)] = true;
            }
        }

        return $found;
    }

    private static function published(Builder $product): void
    {
        $product->where('is_visible', true)->where('published_at', '<=', Carbon::now());
    }
}
