<?php

declare(strict_types=1);

namespace App\Support;

use App\DTO\AllocationPlan;
use App\Stock\BundleContents;
use App\Stock\BundleItem;
use App\Stock\StockRecipe;

/**
 * The allocation plan of the order being written, how much of each plan
 * entry the order's lines have reserved so far, and the recipes of its SKUs
 * as StockLock read them once it held their rows.
 *
 * Shopper reserves stock once per cart line, so two lines of one product
 * call the allocator twice: each call takes only what is left of the
 * product's entries, and the plan as a whole is reserved exactly once.
 *
 * The recipes cannot change until the order's transaction ends (every
 * recipe write holds the same rows), and CreateOrder clears them before it
 * does: while they are set, the item stamp (BundleContents::stamp()), the
 * reservation's stock reads and its movements (HasBundleStock) take them from
 * here instead of reading them again per line.
 */
final class CheckoutAllocationContext
{
    private ?AllocationPlan $plan = null;

    /** @var array<string, int> */
    private array $taken = [];

    /** @var array<string, StockRecipe> */
    private array $recipes = [];

    /** @var array<string, list<BundleItem>>|null "type:id" of each bundle => its contents, read once */
    private ?array $contents = null;

    private ?int $orderId = null;

    /**
     * @param  array<string, StockRecipe>  $recipes  "type:id" of each SKU the order moves => its recipe, as held (StockLock::hold())
     */
    public function set(AllocationPlan $plan, array $recipes = []): void
    {
        $this->clear();
        $this->plan = $plan;
        $this->recipes = $recipes;
    }

    public function get(): ?AllocationPlan
    {
        return $this->plan;
    }

    public function clear(): void
    {
        $this->plan = null;
        $this->taken = [];
        $this->recipes = [];
        $this->contents = null;
        $this->orderId = null;
    }

    /**
     * Units of the plan entry (shipment index, line index) reserved so far.
     */
    public function taken(int $shipment, int $line): int
    {
        return $this->taken[$shipment.':'.$line] ?? 0;
    }

    public function take(int $shipment, int $line, int $quantity): void
    {
        $this->taken[$shipment.':'.$line] = $this->taken($shipment, $line) + $quantity;
    }

    /** The held recipe of a SKU of the order being written; null outside it. */
    public function recipe(string $sku): ?StockRecipe
    {
        return $this->recipes[$sku] ?? null;
    }

    /**
     * Whether the SKU is one of the order being written, whose item is
     * created now: from then on that order's movements take the held recipes
     * (recipeOfOrder()).
     */
    public function writes(int $orderId, string $sku): bool
    {
        if (! isset($this->recipes[$sku])) {
            return false;
        }

        $this->orderId ??= $orderId;

        return true;
    }

    /**
     * What a SKU of the order is made of (BundleContents::now()), read once
     * for all of the order's bundles; null when it is sold as itself.
     *
     * @return list<BundleItem>|null
     */
    public function contents(string $sku): ?array
    {
        if (! ($this->recipes[$sku] ?? null)?->bundle) {
            return null;
        }

        if ($this->contents === null) {
            $this->contents = [];
            $bundles = array_keys(array_filter($this->recipes, static fn (StockRecipe $held): bool => $held->bundle));

            foreach (collect($bundles)->map(StockRecipe::split(...))->groupBy(0) as $type => $skus) {
                foreach (BundleContents::now((string) $type, $skus->pluck(1)) as $id => $items) {
                    $this->contents[StockRecipe::key((string) $type, (int) $id)] = $items;
                }
            }
        }

        return $this->contents[$sku] ?? null;
    }

    /** The held recipe a movement of the order being written takes; null for any other order. */
    public function recipeOfOrder(int $orderId, string $sku): ?StockRecipe
    {
        return $this->orderId === $orderId ? $this->recipe($sku) : null;
    }
}
