<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\ConfigurationUrlParser;

/**
 * Whether a database connection is one a PostgreSQL race replay may wipe.
 * Those replays commit their rows so a second session sees them, so they
 * empty every table of the database around each test (migrate:fresh on the
 * first). They run only when all of these hold:
 *
 *   - the run opted in: OCEANMALL_PG_CONCURRENCY_TEST=1 in the process
 *     environment (not .env), next to DB_CONNECTION=pgsql;
 *   - the connection, as the application resolves it (DB_URL included), is
 *     PostgreSQL on a loopback host;
 *   - its database is named *_phpunit or *_test.
 *
 * A tunnel to a real database listens on loopback too, so the name is what
 * marks a database as disposable.
 */
final class DisposablePostgres
{
    public const string OPT_IN = 'OCEANMALL_PG_CONCURRENCY_TEST';

    private const array LOOPBACK = ['127.0.0.1', 'localhost', '::1'];

    /**
     * Why the connection must not be wiped; null when it may.
     *
     * @param  array<string, mixed>  $connection  A connection's configuration, as resolvedConnection() returns it
     */
    public static function refusal(array $connection, string|false|null $optIn): ?string
    {
        $database = (string) ($connection['database'] ?? '');

        return match (true) {
            $optIn !== '1' => 'Set '.self::OPT_IN.'=1 to replay PostgreSQL races: they empty every table of the test database.',
            ($connection['driver'] ?? null) !== 'pgsql' => 'Replays a PostgreSQL row-lock race; SQLite takes no row locks.',
            ! in_array($connection['host'] ?? null, self::LOOPBACK, true) => 'Refused host '.json_encode($connection['host'] ?? null).': only a loopback test database is wiped.',
            preg_match('/_(phpunit|test)$/', $database) !== 1 => 'Refused database '.json_encode($database).': only a database named *_phpunit or *_test is wiped.',
            default => null,
        };
    }

    /**
     * The default connection as the application resolves it when it
     * connects (DB_URL merged in), without connecting.
     *
     * @return array<string, mixed>
     */
    public static function resolvedConnection(): array
    {
        $name = (string) config('database.default');

        return (new ConfigurationUrlParser)->parseConfiguration((array) config("database.connections.{$name}"));
    }
}
