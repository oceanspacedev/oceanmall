<?php

declare(strict_types=1);

namespace App\Stock;

use DateTimeInterface;

/**
 * Stock per warehouse and stock unit, that lines of one cart or one staff
 * move take from in turn: a bundle and its component sold on their own share
 * the component's units. Kept in memory; nothing here writes stock.
 */
final class StockPool
{
    /**
     * @param  array<string, array<int, int>>  $stock  "type:id" of each unit => warehouse id => units
     */
    private function __construct(private array $stock) {}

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

        if ($components !== []) {
            $existing = StockLevels::existing(array_keys($components));

            foreach (array_keys($components) as $unit) {
                if (! isset($existing[$unit])) {
                    $stock[$unit] = [];
                }
            }
        }

        return new self($stock);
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
     * Takes $sold units of the recipe from the warehouses that give the most
     * first; what none can give is taken from none.
     */
    public function takeWherever(StockRecipe $recipe, int $sold): void
    {
        if (! $recipe->bundle) {
            $this->takeWhereverPlain($recipe, $sold);

            return;
        }

        $warehouses = $this->warehouses($recipe);
        usort($warehouses, fn (int $a, int $b): int => [$this->in($recipe, $b), $a] <=> [$this->in($recipe, $a), $b]);

        foreach ($warehouses as $inventoryId) {
            $taken = min($sold, $this->in($recipe, $inventoryId));

            if ($taken > 0) {
                $this->take($recipe, $inventoryId, $taken);
                $sold -= $taken;
            }
        }
    }

    /**
     * A plain SKU: from the warehouses with stock, the rest from the first
     * warehouse, so its total stays its ledger sum less what was sold.
     */
    private function takeWhereverPlain(StockRecipe $recipe, int $sold): void
    {
        $unit = (string) array_key_first($recipe->units);
        $warehouses = $this->stock[$unit] ?? [];
        arsort($warehouses);

        foreach ($warehouses as $inventoryId => $units) {
            $taken = min($sold, max(0, $units));
            $this->stock[$unit][$inventoryId] -= $taken;
            $sold -= $taken;
        }

        if ($sold > 0) {
            $first = array_key_first($this->stock[$unit] ?? []) ?? 0;
            $this->stock[$unit][$first] = ($this->stock[$unit][$first] ?? 0) - $sold;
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
