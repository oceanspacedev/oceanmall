<?php

declare(strict_types=1);

namespace App\Stock;

use App\Models\BundleComponent;
use App\Support\CheckoutAllocationContext;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;

/**
 * Shopper's stock members (HasStock) for a SKU that may be a bundle: its stock
 * is what its components make up (StockLevels), and an order's movement of it
 * moves its components (StockMovements). A plain SKU behaves as in Shopper.
 * Every Shopper and store mutator (mutateStock, decreaseStock, setStock)
 * writes through createStockMutation(); inventoryHistories() stays the SKU's
 * own ledger.
 *
 * @mixin Model
 */
trait HasBundleStock
{
    /** A deleted SKU is no bundle any more; what open orders took of its components comes back from their own rows. */
    public static function bootHasBundleStock(): void
    {
        static::deleted(static function (Model $sku): void {
            BundleComponent::query()
                ->where('bundle_type', $sku->getMorphClass())
                ->where('bundle_id', $sku->getKey())
                ->delete();
        });
    }

    /**
     * Shopper's clearStock() (a SKU deleted, or its stock entered anew),
     * except that the SKU's bundle rows stay: they move no stock (quantity 0)
     * and say what each order sold and got back of the SKU as a bundle
     * (StockMovements::OWN_UNITS), which returns and the finance report read
     * after the SKU is gone.
     */
    public function clearStock(
        ?int $inventoryId = null,
        ?int $newQuantity = null,
        int $oldQuantity = 0,
        ?string $event = null,
        ?string $description = null,
        ?int $userId = null,
        ?Model $reference = null,
    ): bool {
        $this->inventoryHistories()
            ->where(static fn ($rows) => $rows->whereNull('bundle_units')->orWhereNotNull('bundle_id'))
            ->delete();

        if ($inventoryId && $newQuantity) {
            $this->createStockMutation($newQuantity, $inventoryId, $oldQuantity, $event, $description, $userId, $reference);
        }

        return true;
    }

    /**
     * @param  Collection<int, Model>  $models
     */
    public static function loadCurrentStock(Collection $models): void
    {
        if ($models->isEmpty()) {
            return;
        }

        $recipes = StockRecipes::forModels($models);
        $stock = StockLevels::totals($recipes);

        $models->each(static function (Model $model) use ($stock): void {
            $model->setAttribute('real_stock', $stock[StockRecipe::key($model->getMorphClass(), (int) $model->getKey())] ?? 0);
        });
    }

    /**
     * @param  Collection<int, Model>  $models
     */
    public static function loadStockForInventory(Collection $models, int $inventoryId): void
    {
        if ($models->isEmpty()) {
            return;
        }

        $stock = StockLevels::in(StockRecipes::forModels($models), $inventoryId);

        $models->each(static function (Model $model) use ($stock): void {
            $model->setAttribute('real_stock', $stock[StockRecipe::key($model->getMorphClass(), (int) $model->getKey())] ?? 0);
        });
    }

    public function getStock(string|DateTimeInterface|null $date = null): int
    {
        $recipe = $this->recipeNow();

        if (! $recipe->bundle) {
            return parent::getStock($date);
        }

        return StockLevels::totals([$recipe->sku => $recipe], $date)[$recipe->sku];
    }

    /**
     * A bundle's stock in the warehouse, read without a lock: inside a
     * transaction its component rows are held first (StockLock), so the read
     * sees every committed movement. A plain SKU's as Shopper reads it.
     */
    public function stockInventory(int $inventoryId, ?string $date = null): int
    {
        $recipe = $this->recipeNow();

        if (! $recipe->bundle) {
            return parent::stockInventory($inventoryId, $date);
        }

        return StockLevels::in([$recipe->sku => $recipe], $inventoryId, $date)[$recipe->sku];
    }

    /**
     * An order moves the stock its recipe for the SKU takes
     * (StockRecipes::forOrder()); anything else moves a plain SKU's own stock.
     * A bundle's stock is never typed in: it is its components'.
     */
    public function createStockMutation(
        int $quantity,
        int $inventoryId,
        int $oldQuantity = 0,
        ?string $event = null,
        ?string $description = null,
        ?int $userId = null,
        ?Model $reference = null,
    ): InventoryHistory {
        $recipe = $reference instanceof Order
            ? resolve(CheckoutAllocationContext::class)->recipeOfOrder((int) $reference->getKey(), $this->stockKey())
                ?? StockRecipes::ofOrder($reference, $this->getMorphClass(), (int) $this->getKey())
            : $this->recipeNow();

        if (! $recipe->bundle) {
            return parent::createStockMutation($quantity, $inventoryId, $oldQuantity, $event, $description, $userId, $reference);
        }

        return StockMovements::bundle($recipe, $quantity, $inventoryId, $oldQuantity, $event, $description, $userId, $reference);
    }

    /** The SKU's recipe now: as the order being written holds it (CheckoutAllocationContext), else as linked. */
    private function recipeNow(): StockRecipe
    {
        return resolve(CheckoutAllocationContext::class)->recipe($this->stockKey()) ?? StockRecipes::of($this);
    }

    private function stockKey(): string
    {
        return StockRecipe::key($this->getMorphClass(), (int) $this->getKey());
    }
}
