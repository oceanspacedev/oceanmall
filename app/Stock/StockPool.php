<?php

declare(strict_types=1);

namespace App\Stock;

use App\Actions\Warehouse\SuggestAllocation;
use DateTimeInterface;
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
     * without a bundle no two SKUs share units, so the order changes
     * nothing there.
     *
     * @template TLine of CartLine
     *
     * @param  Collection<int, TLine>  $lines  With their purchasable
     * @param  array<string, StockRecipe>  $recipes  "type:id" => recipe (StockRecipes)
     * @return Collection<int, TLine>
     */
    public static function servingOrder(Collection $lines, array $recipes): Collection
    {
        $rank = static function (CartLine $line) use ($recipes): array {
            $sku = $line->purchasable;
            $recipe = $sku instanceof Model ? $recipes[StockRecipe::key($sku->getMorphClass(), (int) $sku->getKey())] ?? null : null;
            $group = match (true) {
                $sku instanceof Model && SuggestAllocation::sellsWithoutStock($sku) => 3,
                $recipe?->bundle !== true => 2,
                count($recipe->units) > 1 => 0,
                max($recipe->units) > 1 => 1,
                default => 2,
            };

            return [$group, (int) $line->getKey()];
        };

        return $lines->sort(static fn (CartLine $a, CartLine $b): int => $rank($a) <=> $rank($b))->values();
    }

    /**
     * @param  array<string, array<int, int>>  $stock  "type:id" of each unit => warehouse id => units
     * @param  array<string, true>  $gone  "type:id" of each bundle component that no longer exists
     */
    private function __construct(private array $stock, private readonly array $gone = []) {}

    /**
     * The units of these recipes as they stand (StockLevels), in two queries,
     * three when a recipe is a bundle (its components must still exist).
     *
     * @param  array<string, StockRecipe>  $recipes
     * @param  list<int>|null  $inventoryIds  null = every warehouse
     */
    public static function load(array $recipes, ?array $inventoryIds = null, DateTimeInterface|string|null $at = null): self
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

        $stock = StockLevels::sums(array_keys($units), $inventoryIds, $at);
        $gone = $components === [] ? [] : array_diff_key($components, StockLevels::existing(array_keys($components)));

        foreach (array_keys($gone) as $unit) {
            $stock[$unit] = [];
        }

        return new self($stock, $gone);
    }

    /**
     * Whether the recipe is a bundle that misses a component (deleted, or a
     * variant of a trashed product: StockLevels::existing()). It makes no
     * bundle anywhere, and nobody can get the goods, so it is not sold
     * without stock either.
     */
    public function incomplete(StockRecipe $recipe): bool
    {
        return $recipe->bundle && array_intersect_key($recipe->units, $this->gone) !== [];
    }

    /** Sold units of the recipe the warehouse can give. */
    public function in(StockRecipe $recipe, int $inventoryId): int
    {
        return $recipe->bundle
            ? $recipe->available(fn (string $unit): int => $this->stock[$unit][$inventoryId] ?? 0)
            : (int) ($this->stock[array_key_first($recipe->units)][$inventoryId] ?? 0);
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
     * all when the stock is short. Takes nothing.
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

        foreach ($available as $inventoryId => $units) {
            if ($units >= $sold) {
                return [[$inventoryId, $sold]];
            }
        }

        $drawn = [];

        foreach ($available as $inventoryId => $units) {
            if ($sold <= 0) {
                break;
            }

            $drawn[] = [$inventoryId, min($units, $sold)];
            $sold -= $units;
        }

        return $drawn;
    }

    /**
     * Takes $sold units of the recipe from the warehouses draw() names. What
     * they lack is taken below zero from the default or the first warehouse
     * for a plain SKU, whose total stays its ledger sum less what was sold,
     * and not at all for a bundle.
     */
    public function takeWherever(StockRecipe $recipe, int $sold, ?int $default = null): void
    {
        foreach ($this->draw($recipe, $sold, $default) as [$inventoryId, $units]) {
            $this->take($recipe, $inventoryId, $units);
            $sold -= $units;
        }

        if ($sold > 0 && ! $recipe->bundle) {
            $this->take($recipe, $default ?? $this->warehouses($recipe)[0] ?? 0, $sold);
        }
    }

    /**
     * @return list<int> the warehouses holding any of the recipe's first unit
     */
    private function warehouses(StockRecipe $recipe): array
    {
        return array_keys($this->stock[array_key_first($recipe->units)] ?? []);
    }
}
