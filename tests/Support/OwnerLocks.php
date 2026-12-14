<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\CartLock;
use Illuminate\Support\Facades\DB;

/**
 * Recognises, among executed statements, the ones App\Support\CartLock
 * holds a cart's owner with before any cart (steps 0 and 1 of its order),
 * as the database the test runs on writes them:
 *
 *   - the customer: the users row FOR NO KEY UPDATE on PostgreSQL (never
 *     FOR UPDATE: an order's foreign key would wait for it); on MySQL the
 *     customer's row of cart_owner_locks, then the users row read without a
 *     lock; on SQLite, which takes no locks, the users row read;
 *   - a guest cart's owner key: PostgreSQL's advisory lock; on MySQL the
 *     key's row of cart_owner_locks; nothing on SQLite.
 *
 * MySQL's two halves of cart_owner_locks are told apart by the row asked
 * for, so a statement comes with its bindings.
 */
final class OwnerLocks
{
    /** A row of cart_owner_locks (MySQL, MariaDB), as CartLock::holdRow() locks it; a waiting statement names the row. */
    public const string ROW = '/^select "id" from "cart_owner_locks" where "id" = (\?|\d+) limit 1 for update$/';

    /**
     * The users row of the customer, as CartLock::holdCustomer() reads it
     * on this database.
     */
    public static function customerRow(): string
    {
        $lock = DB::getDriverName() === 'pgsql' ? ' for no key update' : '';

        return '/^select "id" from "users" where "users"\."id" = \? limit 1'.$lock.'$/';
    }

    /**
     * @param  array<int, mixed>  $bindings
     */
    public static function holdsCustomer(string $sql, array $bindings): bool
    {
        return preg_match(self::customerRow(), $sql) === 1 || self::row($sql, $bindings, customers: true);
    }

    /**
     * @param  array<int, mixed>  $bindings
     */
    public static function holdsOwnerKey(string $sql, array $bindings): bool
    {
        return str_starts_with($sql, 'select pg_advisory_xact_lock(') || self::row($sql, $bindings, customers: false);
    }

    /**
     * @param  array<int, mixed>  $bindings
     */
    public static function holds(string $sql, array $bindings): bool
    {
        return self::holdsCustomer($sql, $bindings) || self::holdsOwnerKey($sql, $bindings);
    }

    /**
     * Whether the statement locks a row of the customers' half of
     * cart_owner_locks, or of the owner keys' half.
     *
     * @param  array<int, mixed>  $bindings  Empty for a statement that names its row (a waiting one)
     */
    public static function row(string $sql, array $bindings, bool $customers): bool
    {
        if (preg_match(self::ROW, $sql, $match) !== 1) {
            return false;
        }

        $row = $match[1] === '?' ? ($bindings[0] ?? null) : $match[1];

        return is_numeric($row) && ((int) $row < CartLock::OWNER_LOCK_ROWS) === $customers;
    }
}
