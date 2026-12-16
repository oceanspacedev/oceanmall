<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The cart, checkout and stock locks read a row again once its lock was
 * waited for (CartOwner::writeOnce(): find, hold, refresh) and expect the
 * committed row: READ COMMITTED, PostgreSQL's default. InnoDB's default,
 * REPEATABLE READ, answers that read from the snapshot taken before the
 * wait, so a cart ordered meanwhile still reads as open (replayed on MySQL
 * by CartChangesDuringOrderPostgresTest). The level is pinned in
 * config/database.php and is not an env setting.
 */
final class MysqlIsolationLevelTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string}>
     */
    public static function connections(): iterable
    {
        yield 'mysql' => ['mysql'];
        yield 'mariadb' => ['mariadb'];
    }

    #[DataProvider('connections')]
    public function test_the_connection_runs_at_read_committed(string $connection): void
    {
        $this->assertSame('READ COMMITTED', config("database.connections.{$connection}.isolation_level"));
    }

    public function test_a_mysql_session_is_at_read_committed(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Asks a MySQL session for its isolation level.');
        }

        $this->assertSame('READ-COMMITTED', DB::scalar('select @@session.transaction_isolation'));
    }
}
