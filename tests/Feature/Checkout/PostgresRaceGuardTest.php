<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\DisposablePostgres;
use Tests\TestCase;

/**
 * The race replays (Tests\PostgresRaceTestCase, on PostgreSQL or MySQL)
 * empty every table of their database. They run only against an opted-in,
 * loopback database named *_phpunit or *_test, and refuse anything else
 * before a query.
 */
final class PostgresRaceGuardTest extends TestCase
{
    private const array TEST_DATABASE = ['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'oceanmall_candidate_phpunit'];

    private const array MYSQL_TEST_DATABASE = ['driver' => 'mysql', 'host' => '127.0.0.1', 'database' => 'oceanmall_test'];

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string|false|null, 2: string|null}>
     */
    public static function connections(): iterable
    {
        yield 'opted-in loopback *_phpunit' => [self::TEST_DATABASE, '1', null];
        yield 'opted-in loopback *_test' => [[...self::TEST_DATABASE, 'host' => 'localhost', 'database' => 'oceanmall_test'], '1', null];
        yield 'opted-in ::1' => [[...self::TEST_DATABASE, 'host' => '::1'], '1', null];
        yield 'not opted in' => [self::TEST_DATABASE, false, 'Set OCEANMALL_PG_CONCURRENCY_TEST=1'];
        yield 'opt-in other than 1' => [self::TEST_DATABASE, 'true', 'Set OCEANMALL_PG_CONCURRENCY_TEST=1'];
        yield 'sqlite' => [[...self::TEST_DATABASE, 'driver' => 'sqlite'], '1', 'SQLite takes no row locks'];
        yield 'remote host' => [[...self::TEST_DATABASE, 'host' => 'db.internal'], '1', 'Refused host "db.internal"'];
        yield 'no host' => [[...self::TEST_DATABASE, 'host' => null], '1', 'Refused host null'];
        yield 'a database not named for tests' => [[...self::TEST_DATABASE, 'database' => 'oceanmall'], '1', 'Refused database "oceanmall"'];
        yield 'test only inside the name' => [[...self::TEST_DATABASE, 'database' => 'oceanmall_test_backup'], '1', 'Refused database "oceanmall_test_backup"'];
        yield 'phpunit without the underscore' => [[...self::TEST_DATABASE, 'database' => 'oceanmallphpunit'], '1', 'Refused database "oceanmallphpunit"'];
        yield 'mysql: opted-in loopback *_test' => [[...self::MYSQL_TEST_DATABASE], '1', null];
        yield 'mysql: opted-in localhost *_phpunit' => [[...self::MYSQL_TEST_DATABASE, 'host' => 'localhost', 'database' => 'oceanmall_candidate_phpunit'], '1', null];
        yield 'mysql: not opted in' => [self::MYSQL_TEST_DATABASE, null, 'Set OCEANMALL_PG_CONCURRENCY_TEST=1'];
        yield 'mysql: remote host' => [[...self::MYSQL_TEST_DATABASE, 'host' => 'db.internal'], '1', 'Refused host "db.internal"'];
        yield 'mysql: a database not named for tests' => [[...self::MYSQL_TEST_DATABASE, 'database' => 'oceanmall'], '1', 'Refused database "oceanmall"'];
        yield 'mysql: a socket, which is used instead of the host' => [[...self::MYSQL_TEST_DATABASE, 'unix_socket' => '/tmp/mysql.sock'], '1', 'Refused socket "/tmp/mysql.sock"'];
        yield 'mysql: no socket set' => [[...self::MYSQL_TEST_DATABASE, 'unix_socket' => ''], '1', null];
        yield 'mariadb, which has no replay' => [[...self::MYSQL_TEST_DATABASE, 'driver' => 'mariadb'], '1', 'on PostgreSQL or MySQL only'];
    }

    /**
     * @param  array<string, mixed>  $connection
     */
    #[DataProvider('connections')]
    public function test_only_an_opted_in_loopback_test_database_is_wiped(array $connection, string|false|null $optIn, ?string $refused): void
    {
        $refusal = DisposablePostgres::refusal($connection, $optIn);

        if ($refused === null) {
            $this->assertNull($refusal);
        } else {
            $this->assertStringContainsString($refused, (string) $refusal);
        }
    }

    public function test_the_connection_is_judged_as_the_application_resolves_it_a_database_url_included(): void
    {
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql.host' => '127.0.0.1',
            'database.connections.pgsql.database' => 'oceanmall_candidate_phpunit',
            'database.connections.pgsql.url' => 'pgsql://user:secret@db.internal:5432/oceanmall',
        ]);

        $resolved = DisposablePostgres::resolvedConnection();

        $this->assertSame(['db.internal', 'oceanmall'], [$resolved['host'], $resolved['database']]);
        $this->assertStringContainsString('Refused host "db.internal"', (string) DisposablePostgres::refusal($resolved, '1'));
    }

    /**
     * MySQL's URL may name a socket too (?unix_socket=), which the
     * connector uses instead of the host.
     */
    public function test_a_mysql_url_is_resolved_before_it_is_judged(): void
    {
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.host' => '127.0.0.1',
            'database.connections.mysql.database' => 'oceanmall_test',
            'database.connections.mysql.unix_socket' => '',
            'database.connections.mysql.url' => 'mysql://user:secret@db.internal:3306/oceanmall',
        ]);

        $resolved = DisposablePostgres::resolvedConnection();

        $this->assertSame(['mysql', 'db.internal', 'oceanmall'], [$resolved['driver'], $resolved['host'], $resolved['database']]);
        $this->assertStringContainsString('Refused host "db.internal"', (string) DisposablePostgres::refusal($resolved, '1'));

        config(['database.connections.mysql.url' => 'mysql://user:secret@127.0.0.1:3306/oceanmall_test?unix_socket=/tmp/tunnel.sock']);

        $this->assertStringContainsString('Refused socket "/tmp/tunnel.sock"', (string) DisposablePostgres::refusal(DisposablePostgres::resolvedConnection(), '1'));
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: string}>
     */
    public static function databasesNotForTests(): iterable
    {
        yield 'mysql: a database not named for tests' => [['DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'oceanmall_production'], 'Refused database "oceanmall_production"'];
        yield 'a database not named for tests' => [['DB_DATABASE' => 'oceanmall_production'], 'Refused database "oceanmall_production"'];
        yield 'a URL naming another database' => [
            ['DB_DATABASE' => 'oceanmall_candidate_phpunit', 'DB_URL' => 'pgsql://guard:guard@127.0.0.1:1/oceanmall_production'],
            'Refused database "oceanmall_production"',
        ];
    }

    /**
     * The replays themselves, run as CI or a developer would run them, opted in
     * against a database that is not a test database. The database sits on a
     * closed port: a single query (DatabaseTruncation's migrate:fresh or
     * truncate, the teardown, app boot) would fail the run with a connection
     * error, so a skip proves nothing reached it.
     *
     * @param  array<string, string>  $database
     */
    #[DataProvider('databasesNotForTests')]
    public function test_the_replays_skip_a_database_not_named_for_tests_before_any_query(array $database, string $refused): void
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'pg-race-guard-');
        $run = new Process(
            [PHP_BINARY, 'vendor/bin/phpunit', '--log-teamcity', $log, 'tests/Feature/Checkout/CartChangesDuringOrderPostgresTest.php', 'tests/Feature/Checkout/PagePricingAndLoginMergePostgresTest.php', 'tests/Feature/Checkout/StockLockOrderPostgresTest.php', 'tests/Feature/Checkout/CustomerCartPostgresTest.php'],
            base_path(),
            [
                DisposablePostgres::OPT_IN => '1',
                'DB_CONNECTION' => 'pgsql',
                'DB_HOST' => '127.0.0.1',
                'DB_PORT' => '1',
                'DB_USERNAME' => 'guard',
                'DB_PASSWORD' => 'guard',
                'DB_URL' => '',
                ...$database,
            ],
            null,
            120,
        );
        $run->run();
        $events = (string) file_get_contents($log);
        unlink($log);

        $this->assertSame(0, $run->getExitCode(), "The replay ran against the database:\n".$run->getOutput().$run->getErrorOutput());
        $started = preg_match_all('/##teamcity\\[testStarted /', $events);
        $this->assertGreaterThan(0, $started);
        $this->assertSame($started, preg_match_all("/##teamcity\\[testIgnored name='test_[a-z_]+' message='[^']*".preg_quote($refused, '/').'/', $events), "Every replay is skipped for the database:\n".$events);
    }
}
