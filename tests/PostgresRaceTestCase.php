<?php

declare(strict_types=1);

namespace Tests;

use App\Actions\CreateOrder;
use App\Models\CartCheckout;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Order;
use Symfony\Component\Process\Process;
use Tests\Support\DisposablePostgres;
use Tests\Support\OwnerLocks;
use Throwable;

/**
 * A race replayed with two real sessions, on PostgreSQL or on MySQL (the
 * databases the store runs on; the class keeps the name it had when there
 * was one). The statements a replay names are written as PostgreSQL and
 * SQLite write them: on MySQL the executed statements (Tests\TestCase) and
 * the one a session waits at (lockWaitOf()) are read in that notation, and
 * what the two databases lock differently has a name here (customerHeld(),
 * assertWaitedAtCustomer(), assertWaitedAtOwnerKey(), assertNoDeadlock()).
 * DatabaseTruncation
 * empties every table around each test (migrate:fresh on its first run), so
 * the database is proven disposable (DisposablePostgres) before the trait
 * runs: the opt-in and the driver before the application boots, the
 * connection the application resolved (host, database name, DB_URL) before
 * any trait. Anything else skips the test without a query, and teardown
 * empties only a database that passed.
 */
abstract class PostgresRaceTestCase extends TestCase
{
    use DatabaseTruncation;

    private const string OBSERVER = 'pgsql_race_observer';

    /**
     * Kept through the truncation: the rows MySQL holds a cart's owner on,
     * which the migration filled (CartLock::holdRow() expects them there).
     *
     * @var list<string>
     */
    protected $exceptTables = ['cart_owner_locks'];

    private bool $disposable = false;

    protected function setUp(): void
    {
        if (getenv(DisposablePostgres::OPT_IN) !== '1' || ! in_array(getenv('DB_CONNECTION'), DisposablePostgres::REPLAYED, true)) {
            $this->markTestSkipped('Replays a row-lock race: needs DB_CONNECTION=pgsql or mysql and '.DisposablePostgres::OPT_IN.'=1 (it empties the test database).');
        }

        parent::setUp();
    }

    /**
     * Runs before DatabaseTruncation, right after the application booted.
     *
     * @return array<class-string, class-string>
     */
    protected function setUpTraits()
    {
        $refusal = DisposablePostgres::refusal(DisposablePostgres::resolvedConnection(), getenv(DisposablePostgres::OPT_IN));

        if ($refusal !== null) {
            $this->markTestSkipped($refusal);
        }

        $this->disposable = true;

        return parent::setUpTraits();
    }

    protected function tearDown(): void
    {
        if ($this->disposable && $this->app !== null) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack(0);
            }

            $this->truncateTablesForAllConnections();
            DB::purge(self::OBSERVER);
        }

        parent::tearDown();
    }

    /**
     * The test's own database for a second PHP runtime (an actor script).
     *
     * @return array<string, string>
     */
    protected function actorEnvironment(): array
    {
        $config = DB::connection()->getConfig();

        return [
            'APP_ENV' => 'testing',
            DisposablePostgres::OPT_IN => '1',
            'DB_CONNECTION' => DB::getDefaultConnection(),
            'DB_HOST' => (string) $config['host'],
            'DB_PORT' => (string) $config['port'],
            'DB_DATABASE' => (string) $config['database'],
            'DB_USERNAME' => (string) $config['username'],
            'DB_PASSWORD' => (string) $config['password'],
            'DB_URL' => '',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
        ];
    }

    /**
     * The statement the actor's session waits on for a lock that $blocker
     * (a backend pid, as backendPid() returns it) holds; null when the actor
     * ended, or never waited on $blocker, within the time allowed.
     *
     * Sampled from an observer session of its own, in autocommit: a session
     * inside a transaction sees pg_stat_activity as it was at its first read
     * there, so a sample taken in the order's transaction could name a
     * statement the actor already left. pg_blocking_pids() proves the wait
     * is on $blocker before the statement is attributed to it (on MySQL,
     * the row of performance_schema.data_lock_waits that names both).
     */
    protected function lockWaitOf(Process $actor, int $blocker): ?string
    {
        $observer = $this->observer();
        $deadline = microtime(true) + 20;
        $pid = null;

        while (microtime(true) < $deadline && $actor->isRunning()) {
            $pid ??= $this->lastJsonLine($actor->getOutput())['pid'] ?? null;
            $statement = $pid === null ? null : ($observer->getDriverName() === 'mysql'
                ? self::mysqlLockWait($observer, (int) $pid, $blocker)
                : self::postgresLockWait($observer, (int) $pid, $blocker));

            if ($statement !== null) {
                return $statement;
            }

            usleep(50_000);
        }

        return null;
    }

    /**
     * The backend pid of the test's own session (the default connection).
     */
    protected function backendPid(): int
    {
        return (int) DB::scalar(self::backendPidQuery(DB::getDriverName()));
    }

    /**
     * The statement that answers a session's own id, as lockWaitOf() names
     * sessions (cart-race-actor.php prints it for the second session).
     */
    public static function backendPidQuery(string $driver): string
    {
        return $driver === 'mysql' ? 'select connection_id()' : 'select pg_backend_pid()';
    }

    /**
     * Whether the statement is the one after which CartLock::holdCustomer()
     * has the customer: the users row FOR NO KEY UPDATE, or on MySQL the
     * customer's row of cart_owner_locks.
     */
    protected static function customerHeld(QueryExecuted $query): bool
    {
        return DB::getDriverName() === 'mysql'
            ? OwnerLocks::row($query->sql, $query->bindings, customers: true)
            : str_ends_with($query->sql, 'for no key update');
    }

    /**
     * The session waited for a customer another one holds
     * (CartLock::holdCustomer()): at the users row, or on MySQL at the
     * customer's row of cart_owner_locks (never at an owner key's).
     */
    protected function assertWaitedAtCustomer(?string $waitedAt, string $message): void
    {
        if (DB::getDriverName() === 'mysql') {
            $this->assertTrue(OwnerLocks::row((string) $waitedAt, [], customers: true), $message.' Waited at: '.json_encode($waitedAt));

            return;
        }

        $this->assertMatchesRegularExpression('/^select "id" from "users" where "users"\."id" = (\$1|\d+) limit 1 for no key update$/', (string) $waitedAt, $message);
    }

    /**
     * The session waited for a guest cart's owner key
     * (CartLock::holdOwnerKey()): at the advisory lock, or on MySQL at the
     * key's row of cart_owner_locks (never at a customer's).
     */
    protected function assertWaitedAtOwnerKey(?string $waitedAt, string $message): void
    {
        if (DB::getDriverName() === 'mysql') {
            $this->assertTrue(OwnerLocks::row((string) $waitedAt, [], customers: false), $message.' Waited at: '.json_encode($waitedAt));

            return;
        }

        $this->assertMatchesRegularExpression('/^select pg_advisory_xact_lock\(/', (string) $waitedAt, $message);
    }

    /**
     * The database did not choose the second session as a deadlock's victim
     * (PostgreSQL 40P01; MySQL 40001, error 1213).
     *
     * @param  array<string, mixed>  $actor  What the second session printed last
     */
    protected function assertNoDeadlock(array $actor, string $message): void
    {
        $this->assertNotSame(DB::getDriverName() === 'mysql' ? '40001' : '40P01', $actor['sqlstate'] ?? null, $message);
    }

    /**
     * Places the order and, once its transaction ran the statement starting
     * with $pauseAfter (or the first one it accepts), starts the actor and
     * holds the order until the actor's session waits on a lock the order
     * holds (or the actor ends).
     *
     * @param  string|Closure(QueryExecuted): bool  $pauseAfter
     * @param  array<string, mixed>  $checkout
     * @param  list<string>  $actorArguments
     * @param  (Closure(Connection): void)|null  $whileWaiting  Run once the actor waits, with a third session in autocommit
     * @return array{order: Order|null, error: Throwable|null, paused: bool, waited_at: string|null, actor: array<string, mixed>, actor_output: string}
     */
    protected function orderWhile(string|Closure $pauseAfter, Cart $cart, array $checkout, array $actorArguments, ?Closure $whileWaiting = null): array
    {
        $pauseHere = is_string($pauseAfter)
            ? static fn (QueryExecuted $query): bool => str_starts_with($query->sql, $pauseAfter)
            : $pauseAfter;

        $version = CartCheckout::of($cart)->version();
        $this->assertSame(0, DB::transactionLevel(), 'Nothing wraps the order: the other session must see committed rows.');

        $order = $this->backendPid();
        $actor = $this->actor($actorArguments);
        $waitedAt = null;
        $paused = false;
        $connection = DB::getDefaultConnection();

        DB::listen(function (QueryExecuted $query) use ($actor, $pauseHere, $order, $connection, $whileWaiting, &$waitedAt, &$paused): void {
            if ($paused || $query->connectionName !== $connection || DB::transactionLevel() < 1 || ! $pauseHere($query)) {
                return;
            }

            $paused = true;
            $actor->start();
            $waitedAt = $this->lockWaitOf($actor, $order);

            if ($whileWaiting !== null && $waitedAt !== null) {
                $whileWaiting($this->observer());
            }
        });

        $placed = null;
        $error = null;

        try {
            $placed = resolve(CreateOrder::class)->handle($checkout, $cart, null, null, $version);
        } catch (Throwable $e) {
            $error = $e;
        }

        $actor->wait();

        return [
            'order' => $placed,
            'error' => $error,
            'paused' => $paused,
            'waited_at' => $waitedAt,
            'actor' => $this->lastJsonLine($actor->getOutput()),
            'actor_output' => $actor->getOutput().$actor->getErrorOutput(),
        ];
    }

    /**
     * Runs $write in the test's session and, once it ran the statement
     * $pauseHere accepts, starts $actor and holds the write there until the
     * actor's session waits on a lock the write holds (or the actor ends).
     *
     * @param  Closure(QueryExecuted): bool  $pauseHere
     * @return array{paused: bool, waited_at: string|null, actor: array<string, mixed>, actor_output: string}
     */
    protected function pausedAt(Closure $pauseHere, Process $actor, Closure $write): array
    {
        $this->assertSame(0, DB::transactionLevel(), 'Nothing wraps the write: the other session must see committed rows.');

        $writer = $this->backendPid();
        $connection = DB::getDefaultConnection();
        $paused = false;
        $waitedAt = null;

        DB::listen(function (QueryExecuted $query) use ($actor, $pauseHere, $writer, $connection, &$paused, &$waitedAt): void {
            if ($paused || $query->connectionName !== $connection || ! $pauseHere($query)) {
                return;
            }

            $paused = true;
            $actor->start();
            $waitedAt = $this->lockWaitOf($actor, $writer);
        });

        $write();
        $actor->wait();

        return [
            'paused' => $paused,
            'waited_at' => $waitedAt,
            'actor' => $this->lastJsonLine($actor->getOutput()),
            'actor_output' => $actor->getOutput().$actor->getErrorOutput(),
        ];
    }

    /**
     * The second session: cart-race-actor.php with these arguments, not started.
     *
     * @param  list<string>  $arguments
     */
    protected function actor(array $arguments): Process
    {
        return new Process([PHP_BINARY, base_path('tests/Feature/Checkout/cart-race-actor.php'), ...$arguments], base_path(), $this->actorEnvironment(), null, 60);
    }

    /**
     * @return array<string, mixed>
     */
    protected function lastJsonLine(string $output): array
    {
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $output))));
        $decoded = $lines === [] ? null : json_decode((string) end($lines), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * A session of its own on the test database, outside every transaction.
     */
    private function observer(): Connection
    {
        $config = DB::connection()->getConfig();
        unset($config['name']);
        config(['database.connections.'.self::OBSERVER => $config]);

        return DB::connection(self::OBSERVER);
    }

    private static function postgresLockWait(Connection $observer, int $pid, int $blocker): ?string
    {
        $row = $observer->selectOne(
            'select wait_event_type, query, pg_blocking_pids(pid)::text as blockers from pg_stat_activity where pid = ?',
            [$pid],
        );

        return $row !== null && $row->wait_event_type === 'Lock' && in_array($blocker, self::pids((string) $row->blockers), true)
            ? (string) $row->query
            : null;
    }

    /**
     * The waiting statement in the notation the replays name statements in:
     * identifiers in double quotes, as PostgreSQL and SQLite write them.
     *
     * The waiting session is named by its thread, which asked for the lock.
     * The holder is named by its transaction: the lock of a row the holder
     * inserted is written down by the thread that waits for it, and a
     * waiting transaction is not always listed in innodb_trx.
     */
    private static function mysqlLockWait(Connection $observer, int $pid, int $blocker): ?string
    {
        $row = $observer->selectOne(
            'select waiting.PROCESSLIST_INFO as query
               from performance_schema.data_lock_waits as wait
               join performance_schema.threads as waiting on waiting.THREAD_ID = wait.REQUESTING_THREAD_ID
               join information_schema.innodb_trx as blocking on blocking.trx_id = wait.BLOCKING_ENGINE_TRANSACTION_ID
              where waiting.PROCESSLIST_ID = ? and blocking.trx_mysql_thread_id = ?
              limit 1',
            [$pid, $blocker],
        );

        return $row !== null && $row->query !== null ? strtr((string) $row->query, '`', '"') : null;
    }

    /**
     * @return list<int>
     */
    private static function pids(string $array): array
    {
        return array_values(array_map(intval(...), array_filter(explode(',', trim($array, '{}')), is_numeric(...))));
    }
}
