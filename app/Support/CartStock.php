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
     * component sold on its own. They take from the stock in the plan's order
     * (StockPool::servingOrder(): the lines that need the most in one
     * warehouse first), on every database. A line sold without stock
     * (backorder) is never short, but takes its units all the same, below
     * zero in the default warehouse as its order will: a line after it sees
     * what is left. A bundle that misses a component is never sold without
     * stock: it is short with none left.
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
        $default = null;

        foreach (StockPool::servingOrder($lines, $recipes) as $line) {
            $recipe = $recipes[StockRecipe::key($line->purchasable->getMorphClass(), (int) $line->purchasable->getKey())];

            if (SuggestAllocation::sellsWithoutStock($line->purchasable) && ! $stock->incomplete($recipe)) {
                $default ??= (int) Inventory::query()->orderByDesc('is_default')->orderBy('id')->value('id');
                $stock->takeWherever($recipe, (int) $line->quantity, $default);

                continue;
            }

            $left = max(0, $stock->total($recipe));

            if ((int) $line->quantity > $left) {
                $shortages[(int) $line->id] = $left;
            }

            $stock->takeWherever($recipe, (int) $line->quantity);
        }

        return $shortages;
    }
}
