<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\Warehouse\SuggestAllocation;
use App\Stock\StockPool;
use App\Stock\StockRecipe;
use App\Stock\StockRecipes;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Models\Contracts\Stockable;
use Shopper\Core\Models\Inventory;

/**
 * Lines a cart asks more of than is in stock now. Adding and changing a line
 * checks the stock, but another buyer can take the last unit afterwards: the
 * cart says so before the buyer reaches a refused order.
 */
final class CartStock
{
    /**
     * Lines share stock units: two lines of one product, a bundle and its
     * component sold on its own. They take from the stock as the plan does,
     * in its order (StockPool::servingOrder()) and from its warehouses
     * (StockPool::draw()), so the cart and the courier pick agree. A line
     * sold without stock (backorder) is never short and, coming last, leaves
     * the other lines what there is. A bundle that misses a component is
     * never sold without stock: it is short with none left.
     *
     * @return array<int, int> Line id => units left (0 when sold out), only for lines that ask for more
     */
    public static function shortages(Cart $cart): array
    {
        $cart->loadMissing('lines.purchasable');

        // The lines an order reserves stock for. Read here, never set on the
        // purchasable: the stock must not travel to the page on the model.
        $lines = $cart->lines->filter(static fn (CartLine $line): bool => $line->purchasable instanceof Stockable && $line->purchasable->tracksInventory());

        if ($lines->isEmpty()) {
            return [];
        }

        $recipes = StockRecipes::forModels($lines->pluck('purchasable'));
        $stock = StockPool::load($recipes);
        $shortages = [];
        // Which warehouse a line takes from matters only when a bundle shares its units.
        $default = array_filter($recipes, static fn (StockRecipe $recipe): bool => $recipe->bundle) === []
            ? null
            : Inventory::query()->where('is_default', true)->orderBy('id')->value('id');

        foreach (StockPool::servingOrder($lines, $recipes) as $line) {
            $recipe = $recipes[StockRecipe::key($line->purchasable->getMorphClass(), (int) $line->purchasable->getKey())];

            if (SuggestAllocation::sellsWithoutStock($line->purchasable) && ! $stock->incomplete($recipe)) {
                continue;
            }

            // Each warehouse's units: one below zero takes nothing from another's.
            $left = array_sum(array_column($stock->draw($recipe, (int) $line->quantity, $default), 1));

            if ($left < (int) $line->quantity) {
                $shortages[(int) $line->id] = $left;
            }
        }

        return $shortages;
    }
}
