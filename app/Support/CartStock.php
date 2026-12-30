<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\Warehouse\SuggestAllocation;
use App\Stock\StockPool;
use App\Stock\StockRecipe;
use App\Stock\StockRecipes;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;

/**
 * Lines a cart asks more of than is in stock now. Adding and changing a line
 * checks the stock, but another buyer can take the last unit afterwards: the
 * cart says so before the buyer reaches a refused order.
 */
final class CartStock
{
    /**
     * Lines share stock units: two lines of one product, a bundle and its
     * component sold on its own. They take from the stock in the plan's order
     * (StockPool::servingOrder(): bundles first), on every database.
     *
     * @return array<int, int> Line id => units left (0 when sold out), only for lines that ask for more
     */
    public static function shortages(Cart $cart): array
    {
        $cart->loadMissing('lines.purchasable');

        // Read here, never set on the purchasable: the stock must not travel to the page on the model.
        $lines = $cart->lines->filter(static fn (CartLine $line): bool => $line->purchasable !== null && ! SuggestAllocation::sellsWithoutStock($line->purchasable));

        if ($lines->isEmpty()) {
            return [];
        }

        $recipes = StockRecipes::forModels($lines->pluck('purchasable'));
        $stock = StockPool::load($recipes);
        $shortages = [];

        foreach (StockPool::servingOrder($lines, $recipes) as $line) {
            $recipe = $recipes[StockRecipe::key($line->purchasable->getMorphClass(), (int) $line->purchasable->getKey())];
            $left = max(0, $stock->total($recipe));

            if ((int) $line->quantity > $left) {
                $shortages[(int) $line->id] = $left;
            }

            $stock->takeWherever($recipe, (int) $line->quantity);
        }

        return $shortages;
    }
}
