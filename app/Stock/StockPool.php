<?php

declare(strict_types=1);

namespace App\Stock;

use App\Actions\Warehouse\SuggestAllocation;
use App\Models\ProductVariant;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Shopper\Cart\Models\CartLine;

/**
 * Stock per warehouse and stock unit, that lines of one cart or one staff
 * move take from in turn: a bundle and its component sold on their own share
 * the component's units. Kept in memory; nothing here writes stock.
 */
final class StockPool
{
    /**
     * The order a cart's lines take from the pool in, the same for the plan
     * (SuggestAllocation) and the cart's stock check (CartStock). Lines sold
     * without stock come last: they need no unit that is there, so they
     * leave them all to the other lines. Before them the lines that need the
     * most in one warehouse: a bundle of several components needs them all in
     * one, then a bundle of one component twice or more needs those units in
     * one; a plain SKU and a second SKU for one item (one component, once)
     * take a unit wherever there is one. Each group goes by line id. So the
     * bundle takes a warehouse that can make it before a line that could
     * have shipped from anywhere empties it, in whatever order the lines
     * were added. Not solved: two or more lines that each need several
     * units in one warehouse and share a component, over several nearly
     * empty warehouses, may be refused although a fit exists (each takes
     * the warehouse the plan prefers); they are never oversold. In a cart
     * without a bundle no two SKUs share units, so its lines go by id.
     *
     * @template TLine of CartLine
     *
     * @param  Collection<int, TLine>  $lines  With their purchasable
     * @param  array<string, StockRecipe>  $recipes  "type:id" => recipe (StockRecipes)
     * @return Collection<int, TLine>
     */
    public static function servingOrder(Collection $lines, array $recipes): Collection
    {
        $lines = $lines->sortBy(static fn (CartLine $line): int => (int) $line->getKey())->values();

        if (array_filter($recipes, static fn (StockRecipe $recipe): bool => $recipe->bundle) === []) {
            return $lines;
        }

        // sellsWithoutStock() asks a variant's product: read them all at once.
        EloquentCollection::make($lines->pluck('purchasable')->whereInstanceOf(ProductVariant::class))->loadMissing('product');

        return $lines->sortBy(static function (CartLine $line) use ($recipes): int {
            $sku = $line->purchasable;
            $recipe = $sku instanceof Model ? $recipes[StockRecipe::key($sku->getMorphClass(), (int) $sku->getKey())] ?? null : null;

            return match (true) {
                $sku instanceof Model && SuggestAllocation::sellsWithoutStock($sku) => 3,
                $recipe?->bundle !== true => 2,
                count($recipe->units) > 1 => 0,
                max($recipe->units) > 1 => 1,
                default => 2,
            };
        })->values();
    }

    /**
     * @param  array<string, array<int, int>>  $stock  "type:id" of each unit => warehouse id => units
     * @param  array<string, true>  $gone  "type:id" of each bundle component a bundle cannot take (load())
     */
    private function __construct(private array $stock, private readonly array $gone = []) {}

    /**
     * The units of these recipes as they stand (StockLevels), in two queries,
     * three when a recipe is a bundle (its components must still exist, and
     * be sold).
     *
     * @param  array<string, StockRecipe>  $recipes
     * @param  list<int>|null  $inventoryIds  null = every warehouse
     * @param  bool  $forSale  true: a bundle takes only components a buyer can be sold (StockLevels::sellable()); false: any that still exists (StockLevels::existing()), as a staff move of an order placed before does
     */
    public static function load(array $recipes, ?array $inventoryIds = null, DateTimeInterface|string|null $at = null, bool $forSale = true): self
    {
        $units = [];
        $components = [];

        foreach ($recipes as $recipe) {
            foreach (array_keys($recipe->units) as $unit) {
                $units[$unit] = true;

                if ($recipe->bundle) {
                    $components[$unit] = true;
                }
            }
        }

        $gone = $components === [] ? [] : array_diff_key($components, $forSale ? StockLevels::sellable(array_keys($components)) : StockLevels::existing(array_keys($components)));

        return new self(StockLevels::sums(array_keys($units), $inventoryIds, $at), $gone);
    }

    /**
     * Whether the recipe is a bundle that misses a component (deleted, a
     * variant of a trashed product, or, for a sale, a product the store does
     * not show: load()). It makes no bundle anywhere, and nobody can get the
     * goods, so it is not sold without stock either. The component keeps its
     * own units: read as itself, it counts them.
     */
    public function incomplete(StockRecipe $recipe): bool
    {
        return $recipe->bundle && array_intersect_key($recipe->units, $this->gone) !== [];
    }

    /** Sold units of the recipe the warehouse can give: none of a bundle that misses a component. */
    public function in(StockRecipe $recipe, int $inventoryId): int
    {
        if (! $recipe->bundle) {
            return (int) ($this->stock[array_key_first($recipe->units)][$inventoryId] ?? 0);
        }

        return $this->incomplete($recipe) ? 0 : $recipe->available(fn (string $unit): int => $this->stock[$unit][$inventoryId] ?? 0);
    }

    /**
     * Sold units of the recipe every warehouse together can give: a plain
     * SKU's ledger sum (below zero on backorder), a bundle's per-warehouse
     * units added up.
     */
    public function total(StockRecipe $recipe): int
    {
        if (! $recipe->bundle) {
            return array_sum($this->stock[array_key_first($recipe->units)] ?? []);
        }

        $total = 0;

        foreach ($this->warehouses($recipe) as $inventoryId) {
            $total += $this->in($recipe, $inventoryId);
        }

        return $total;
    }

    /** Takes what $sold units of the recipe use in the warehouse; may go below zero. */
    public function take(StockRecipe $recipe, int $inventoryId, int $sold): void
    {
        foreach ($recipe->take($sold) as $unit => $units) {
            $this->stock[$unit][$inventoryId] = ($this->stock[$unit][$inventoryId] ?? 0) - $units;
        }
    }

    /** Puts back what $sold units of the recipe use in the warehouse. */
    public function give(StockRecipe $recipe, int $inventoryId, int $sold): void
    {
        $this->take($recipe, $inventoryId, -$sold);
    }

    /** The fewest units of the recipe's units left in the warehouse, so a move can tell when one went below zero. */
    public function lowest(StockRecipe $recipe, int $inventoryId): int
    {
        return min(array_map(fn (string $unit): int => $this->stock[$unit][$inventoryId] ?? 0, array_keys($recipe->units)));
    }

    /**
     * The warehouses that give $sold units of the recipe now, as every plan
     * prefers them: the default one first, then the one with the most, then
     * by id; from one alone when it can give them all. Fewer than $sold in
     * all when the stock is short. They are taken from the pool.
     *
     * @return list<array{0: int, 1: int}> [warehouse id, units]
     */
    public function draw(StockRecipe $recipe, int $sold, ?int $default = null): array
    {
        $available = [];

        foreach ($this->warehouses($recipe) as $inventoryId) {
            $units = $this->in($recipe, $inventoryId);

            if ($units > 0) {
                $available[$inventoryId] = $units;
            }
        }

        uksort($available, static fn (int $a, int $b): int => [$b === $default, $available[$b], $a] <=> [$a === $default, $available[$a], $b]);

        $alone = array_filter($available, static fn (int $units): bool => $units >= $sold);
        $drawn = [];

        foreach ($alone === [] ? $available : $alone as $inventoryId => $units) {
            if ($sold <= 0) {
                break;
            }

            $drawn[] = [$inventoryId, min($units, $sold)];
            $this->take($recipe, $inventoryId, min($units, $sold));
            $sold -= $units;
        }

        return $drawn;
    }

    /**
     * @return list<int> the warehouses holding any of the recipe's first unit
     */
    private function warehouses(StockRecipe $recipe): array
    {
        return array_keys($this->stock[array_key_first($recipe->units)] ?? []);
    }
}
