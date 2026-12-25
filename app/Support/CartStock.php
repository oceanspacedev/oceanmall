<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\Warehouse\SuggestAllocation;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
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
     * @return array<int, int> Line id => units left (0 when sold out), only for lines that ask for more
     */
    public static function shortages(Cart $cart): array
    {
        $cart->loadMissing('lines.purchasable');

        // Copies: the stock read here must not travel to the page on the model.
        $lines = $cart->lines
            ->filter(static fn (CartLine $line): bool => $line->purchasable !== null && ! SuggestAllocation::sellsWithoutStock($line->purchasable))
            ->map(static fn (CartLine $line): array => [$line, clone $line->purchasable]);

        $lines->map(static fn (array $entry): object => $entry[1])
            ->groupBy(static fn (object $purchasable): string => $purchasable::class)
            ->each(static fn (Collection $purchasables, string $class) => $class::loadCurrentStock(new EloquentCollection($purchasables->all())));

        return $lines
            ->filter(static fn (array $entry): bool => (int) $entry[0]->quantity > (int) $entry[1]->stock)
            ->mapWithKeys(static fn (array $entry): array => [(int) $entry[0]->id => max(0, (int) $entry[1]->stock)])
            ->all();
    }
}
