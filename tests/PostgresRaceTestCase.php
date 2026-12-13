<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\DisposablePostgres;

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
     * The statement the actor's session waits on for a lock; null when it
     * ended (or never waited) within the time allowed.
     */
    protected function lockWaitOf(Process $actor): ?string
    {
        $deadline = microtime(true) + 20;
        $pid = null;

        while (microtime(true) < $deadline && $actor->isRunning()) {
            $pid ??= $this->lastJsonLine($actor->getOutput())['pid'] ?? null;

            if ($pid !== null) {
                $row = DB::selectOne('select wait_event_type, query from pg_stat_activity where pid = ?', [$pid]);

                if ($row !== null && $row->wait_event_type === 'Lock') {
                    return (string) $row->query;
                }
            }

            usleep(50_000);
        }

        return null;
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
}
