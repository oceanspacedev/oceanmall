<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The store's one order for locking stock rows (the product and variant
 * rows Shopper's LockingStockReserver locks before it reads or writes a
 * row's stock): products by id, then variants by id, then any other
 * stockable table by name and id. A product goes before a variant because
 * Shopper and staff save a product before its variants.
 *
 * Every transaction that locks more than one stock row takes them all here,
 * in one go, before it reads or writes any stock: place order (CreateOrder,
 * before Shopper reserves the lines in cart order) and the staff allocation
 * move (OverrideAllocation, before it moves the lines in the order staff
 * listed them). Two of them then wait at the first row they share holding
 * none of the others. Stock rows come after the cart's rows (CartLock) and,
 * in a staff transaction on an existing order, after the order row. Stock
 * release, restock and the staff stock forms lock no stock row: they only
 * insert stock history.
 */
final class StockLock
{
    /**
     * Holds these rows FOR UPDATE until the transaction ends.
     *
     * @param  iterable<Model>  $rows
     */
    public static function hold(iterable $rows): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('StockLock::hold() runs inside the transaction it serializes.');
        }

        collect($rows)
            ->groupBy(static fn (Model $row): string => $row->getTable())
            ->sortKeysUsing(static fn (string $a, string $b): int => strcmp(self::rank($a), self::rank($b)))
            ->each(static function (Collection $rows): void {
                $model = $rows->first();

                $model->newQueryWithoutScopes()
                    ->whereIn($model->getKeyName(), $rows->map(static fn (Model $row): mixed => $row->getKey())->unique()->sort()->values()->all())
                    ->orderBy($model->getKeyName())
                    ->lockForUpdate()
                    ->pluck($model->getKeyName());
            });
    }

    private static function rank(string $table): string
    {
        return match ($table) {
            shopper_table('products') => '0',
            shopper_table('product_variants') => '1',
            default => '2'.$table,
        };
    }
}
