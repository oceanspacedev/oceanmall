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
use Throwable;

/**
 * A race replayed on PostgreSQL with two real sessions. DatabaseTruncation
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

    private bool $disposable = false;

    protected function setUp(): void
    {
        if (getenv(DisposablePostgres::OPT_IN) !== '1' || getenv('DB_CONNECTION') !== 'pgsql') {
            $this->markTestSkipped('Replays a PostgreSQL race: needs DB_CONNECTION=pgsql and '.DisposablePostgres::OPT_IN.'=1 (it empties the test database).');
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
            'DB_CONNECTION' => 'pgsql',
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
     * is on $blocker before the statement is attributed to it.
     */
    protected function lockWaitOf(Process $actor, int $blocker): ?string
    {
        $observer = $this->observer();
        $deadline = microtime(true) + 20;
        $pid = null;

        while (microtime(true) < $deadline && $actor->isRunning()) {
            $pid ??= $this->lastJsonLine($actor->getOutput())['pid'] ?? null;

            if ($pid !== null) {
                $row = $observer->selectOne(
                    'select wait_event_type, query, pg_blocking_pids(pid)::text as blockers from pg_stat_activity where pid = ?',
                    [$pid],
                );

                if ($row !== null && $row->wait_event_type === 'Lock' && in_array($blocker, self::pids((string) $row->blockers), true)) {
                    return (string) $row->query;
                }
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
        return (int) DB::scalar('select pg_backend_pid()');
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
     * @return array{order: Order|null, error: Throwable|null, paused: bool, waited_at: string|null, actor: array<string, mixed>, actor_output: string}
     */
    protected function orderWhile(string|Closure $pauseAfter, Cart $cart, array $checkout, array $actorArguments): array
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

        DB::listen(function (QueryExecuted $query) use ($actor, $pauseHere, $order, $connection, &$waitedAt, &$paused): void {
            if ($paused || $query->connectionName !== $connection || DB::transactionLevel() < 1 || ! $pauseHere($query)) {
                return;
            }

            $paused = true;
            $actor->start();
            $waitedAt = $this->lockWaitOf($actor, $order);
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

    /**
     * @return list<int>
     */
    private static function pids(string $array): array
    {
        return array_values(array_map(intval(...), array_filter(explode(',', trim($array, '{}')), is_numeric(...))));
    }
}
