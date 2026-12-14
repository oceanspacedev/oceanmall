<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Recognises, among executed statements, one that locks stock history rows.
 * PostgreSQL shows the FOR UPDATE. SQLite, which runs the suite, drops the
 * clause; there the lock shows as the row read Shopper's stockInventory()
 * does inside a transaction (select "quantity" ... to lock and sum in PHP),
 * where a read without a lock sums in SQL.
 */
final class StockLocks
{
    public static function pattern(): string
    {
        $histories = preg_quote(shopper_table('inventory_histories'), '/');

        return DB::getDriverName() === 'pgsql'
            ? '/^select .* from "'.$histories.'" .* for update$/'
            : '/^select "quantity" from "'.$histories.'"/';
    }
}
