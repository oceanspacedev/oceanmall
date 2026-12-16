<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The rows a cart's owner is held on where the database has no lock that
 * ends with the transaction except a row's (MySQL, MariaDB):
 * App\Support\CartLock::holdCustomer() and holdOwnerKey() lock one of them
 * FOR UPDATE. PostgreSQL holds the customer's users row FOR NO KEY UPDATE
 * and the owner key as an advisory lock, and SQLite takes no locks: neither
 * reads this table, so it is filled for MySQL and MariaDB only.
 *
 * MySQL commits the table before its rows: a run that stopped in between
 * is run again, so it creates the table only when it is missing and skips
 * the rows that are there.
 *
 * The rows are all there before the first lock: a transaction that inserts
 * its row and rolls back leaves the transactions waiting for that row in a
 * deadlock (1213). 131,072 rows = 2 x CartLock::OWNER_LOCK_ROWS: the
 * customers' half and the owner keys' half.
 *
 * Expand-only: the previous release never reads it.
 */
return new class extends Migration
{
    private const int ROWS = 131_072;

    public function up(): void
    {
        if (! Schema::hasTable('cart_owner_locks')) {
            Schema::create('cart_owner_locks', static function (Blueprint $table): void {
                $table->unsignedInteger('id')->primary();
            });
        }

        $connection = Schema::getConnection();

        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (array_chunk(range(0, self::ROWS - 1), 4096) as $ids) {
            $connection->table('cart_owner_locks')->insertOrIgnore(array_map(static fn (int $id): array => ['id' => $id], $ids));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_owner_locks');
    }
};
