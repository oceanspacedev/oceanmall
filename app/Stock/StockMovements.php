<?php

declare(strict_types=1);

namespace App\Stock;

use Illuminate\Database\Eloquent\Model;
use LogicException;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;

/**
 * Writes an order's movement of a bundle's stock. The bundle's row records the
 * bundles moved (bundle_units) and moves none of its own stock (quantity 0);
 * each component's row moves the component's stock and names the bundle it
 * moved for. The component rows are also the order's recipe
 * (StockRecipes::forOrder(), BundleContents::ofOrders()).
 *
 * "What the order moved of SKU K itself" is K's rows without a bundle_id,
 * summing coalesce(bundle_units, quantity) (OWN_UNITS).
 */
final class StockMovements
{
    /** SQL for the sold units a row of a SKU itself moved (its bundle row counts its bundles). */
    public const string OWN_UNITS = 'coalesce(bundle_units, quantity)';

    /**
     * @param  int  $quantity  Bundles moved: positive back into stock, negative out
     * @return InventoryHistory The bundle's row
     */
    public static function bundle(
        StockRecipe $recipe,
        int $quantity,
        int $inventoryId,
        int $oldQuantity,
        ?string $event,
        ?string $description,
        ?int $userId,
        ?Model $reference,
    ): InventoryHistory {
        if (! $recipe->bundle) {
            throw new LogicException("[{$recipe->sku}] is no bundle: its own stock moves.");
        }

        // A bundle's stock is its components': only an order moves it.
        if (! $reference instanceof Order) {
            throw new LogicException("The stock of bundle [{$recipe->sku}] moves only with an order: it is its components' stock.");
        }

        [$type, $id] = StockRecipe::split($recipe->sku);
        $shared = [
            'inventory_id' => $inventoryId,
            'event' => $event,
            'description' => $description,
            'user_id' => $userId,
            'reference_type' => $reference->getMorphClass(),
            'reference_id' => $reference->getKey(),
            'bundle_units' => $quantity,
        ];

        $row = InventoryHistory::query()->create([
            ...$shared,
            'stockable_type' => $type,
            'stockable_id' => $id,
            'quantity' => 0,
            'old_quantity' => $oldQuantity,
        ]);

        // Nothing moved: no component row, so none reads as the order's recipe.
        if ($quantity === 0) {
            return $row;
        }

        foreach ($recipe->take($quantity) as $unit => $units) {
            [$componentType, $componentId] = StockRecipe::split($unit);

            InventoryHistory::query()->create([
                ...$shared,
                'stockable_type' => $componentType,
                'stockable_id' => $componentId,
                'quantity' => $units,
                'old_quantity' => 0,
                'bundle_type' => $type,
                'bundle_id' => $id,
            ]);
        }

        return $row;
    }
}
