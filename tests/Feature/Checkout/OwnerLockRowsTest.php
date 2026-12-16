<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\User;
use App\Support\CartLock;
use App\Support\CustomerGone;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\OwnerLocks;
use Tests\TestCase;

/**
 * MySQL and MariaDB hold a cart's owner on a row of cart_owner_locks
 * (CartLock::holdRow()): PostgreSQL's FOR NO KEY UPDATE and its advisory
 * lock have no counterpart there. The rows are locked, never written, so
 * the migration has to have inserted every one of them: a transaction that
 * inserted its row and rolled back left the transactions waiting for that
 * row in a deadlock (1213, replayed by hand with four sessions).
 *
 * What the lock serializes is replayed by the race tests
 * (Tests\PostgresRaceTestCase) on MySQL.
 */
final class OwnerLockRowsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('The rows of cart_owner_locks are held on MySQL and MariaDB only.');
        }
    }

    public function test_the_migration_inserted_every_row(): void
    {
        $rows = DB::table('cart_owner_locks');

        $this->assertSame(2 * CartLock::OWNER_LOCK_ROWS, $rows->count());
        $this->assertSame(0, (int) $rows->min('id'));
        $this->assertSame(2 * CartLock::OWNER_LOCK_ROWS - 1, (int) $rows->max('id'));
    }

    /**
     * The users row is read and not locked: a foreign key reads it with a
     * shared lock, so FOR UPDATE here deadlocked with an order holding the
     * cart this transaction waits for, and a shared lock did through an
     * update of the account waiting between the two
     * (CartChangesDuringOrderPostgresTest replays that one).
     */
    public function test_the_customer_is_held_on_the_customers_row_and_the_users_row_only_read(): void
    {
        $user = User::factory()->create();
        $statements = $this->statementsOf(static fn () => CartLock::holdCustomer($user));

        $this->assertSame(
            ['select "id" from "cart_owner_locks" where "id" = ? limit 1 for update', 'select "id" from "users" where "users"."id" = ? limit 1'],
            array_column($statements, 0),
        );
        $this->assertSame([[$user->id % CartLock::OWNER_LOCK_ROWS], [$user->id]], array_column($statements, 1));
        $this->assertTrue(OwnerLocks::row($statements[0][0], $statements[0][1], customers: true));
    }

    public function test_a_customer_deleted_before_the_row_is_held_is_gone(): void
    {
        $user = User::factory()->create();
        User::query()->whereKey($user->id)->delete();

        $this->expectException(CustomerGone::class);

        DB::transaction(static fn () => CartLock::holdCustomer($user));
    }

    public function test_an_owner_key_is_held_on_a_row_of_the_other_half(): void
    {
        $token = 'f3b0c1de-0000-4000-8000-000000000001';
        $statements = $this->statementsOf(static fn () => CartLock::holdGuestToken($token));

        $this->assertCount(1, $statements);
        $this->assertSame([CartLock::OWNER_LOCK_ROWS + (crc32($token) & 0x7FFFFFFF) % CartLock::OWNER_LOCK_ROWS], $statements[0][1]);
        $this->assertTrue(OwnerLocks::row($statements[0][0], $statements[0][1], customers: false), 'A row of the owner keys\' half, never a customer\'s.');
    }

    /**
     * A row that is missing (a table emptied by hand) must not leave its
     * owners unlocked: FOR UPDATE on a row that is not there locks nothing
     * at READ COMMITTED.
     */
    public function test_a_missing_row_is_inserted_which_holds_it(): void
    {
        $user = User::factory()->create();
        $row = $user->id % CartLock::OWNER_LOCK_ROWS;
        DB::table('cart_owner_locks')->where('id', $row)->delete();

        $statements = $this->statementsOf(static fn () => CartLock::holdCustomer($user));

        $this->assertStringStartsWith('insert into "cart_owner_locks" ("id") values (?) on duplicate key update', $statements[1][0] ?? '');
        $this->assertTrue(DB::table('cart_owner_locks')->where('id', $row)->exists());
    }

    /**
     * @return list<array{0: string, 1: array<int, mixed>}>
     */
    private function statementsOf(callable $held): array
    {
        $statements = [];
        $record = true;
        DB::listen(static function (QueryExecuted $query) use (&$statements, &$record): void {
            if ($record) {
                $statements[] = [$query->sql, $query->bindings];
            }
        });

        DB::transaction($held);
        $record = false;

        return $statements;
    }
}
