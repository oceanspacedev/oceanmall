<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Support\ErrorReport;
use App\Support\ProviderBusy;
use GuzzleHttp\Psr7\Request as Psr7Request;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Sentry\Event;
use Sentry\Options;
use Sentry\Serializer\PayloadSerializer;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Tests\TestCase;

/**
 * What reaches Sentry when something fails, read from the payload the SDK would send.
 */
final class ErrorReportTest extends TestCase
{
    use RefreshDatabase;

    private const string DSN = 'https://publickey@sentry.invalid/1';

    private const array BUYER = [
        'email' => 'siti.aminah@contoh.id',
        'name' => 'Siti Aminah',
        'phone' => '081298765432',
        'street' => 'Jl. Kenanga 9',
        'password' => 'RahasiaBanget1',
    ];

    private TransportInterface $sentry;

    public function createApplication(): Application
    {
        $this->sentry = new class implements TransportInterface
        {
            /** @var list<Event> */
            public array $events = [];

            public function send(Event $event): Result
            {
                $this->events[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        $app = require Application::inferBasePath().'/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
            $app['config']->set('sentry.dsn', self::DSN);
            $app['config']->set('sentry.transport', $this->sentry);
        });
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public function test_a_failed_query_says_which_constraint_broke_and_not_for_whom(): void
    {
        $this->failWith(static function (Request $request): void {
            Log::warning('Alamat baru untuk '.$request->input('email'), $request->all());
            User::factory()->create(['email' => $request->input('email'), 'first_name' => $request->input('name')]);
            User::factory()->create(['email' => $request->input('email'), 'first_name' => $request->input('name')]);
        });

        $sent = $this->onlyReport();

        $this->assertStringContainsString('SQLSTATE[', $sent);
        $this->assertStringContainsString('insert into', $sent);
        $this->assertStringContainsString('/gagal/{token}', $sent);
        $this->assertNamesNobody($sent);
    }

    public function test_a_provider_error_keeps_its_status_and_not_our_key_or_its_answer(): void
    {
        config()->set('komerce.payment_api_key', 'kunci-rahasia-komerce-93');
        Http::fake(['*' => Http::response(['message' => 'Siti Aminah, Jl. Kenanga 9 tidak valid'], 422)]);

        $this->failWith(static function (): void {
            $answer = Http::get('https://api.kurir.test/cari', ['search' => self::BUYER['street'], 'key' => config('komerce.payment_api_key')]);

            report(new RuntimeException('Ditolak dengan kunci '.config('komerce.payment_api_key')));
            $answer->throw();
        });

        $this->assertCount(2, $this->sentry->events);

        foreach ($this->sentry->events as $event) {
            $sent = $this->payload($event);
            $this->assertStringContainsString('api.kurir.test/cari', $sent);
            $this->assertStringNotContainsString('kunci-rahasia-komerce-93', $sent);
            $this->assertNamesNobody($sent);
        }

        $this->assertStringContainsString('status code 422', $this->payload($this->sentry->events[1]));
    }

    public function test_what_is_not_a_fault_is_not_reported(): void
    {
        $this->failWith(static fn (Request $request) => $request->validate(['kota' => 'required']));
        $this->get('/tidak-ada')->assertNotFound();
        report(new ProviderBusy(new Psr7Request('GET', 'https://api.kurir.test')));

        $this->assertSame([], $this->sentry->events);
    }

    public function test_the_storefront_learns_where_to_report_only_with_a_dsn(): void
    {
        config()->set('sentry.release', 'abc123def456');

        $page = (string) $this->get('/login')->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<meta name="error-reports" content="([^"]*)">~', $page, $meta));
        $this->assertEqualsCanonicalizing(
            ['dsn' => self::DSN, 'environment' => 'staging', 'release' => 'abc123def456'],
            json_decode(html_entity_decode($meta[1]), true),
        );

        config()->set('sentry.dsn', null);
        $this->get('/login')->assertOk()->assertDontSee('error-reports', false);
    }

    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        foreach (json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/error-texts.json'), true) as ['said' => $said, 'sent' => $sent]) {
            yield $said => [$said, $sent];
        }

        yield 'MySQL quotes the value' => [
            "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'O'Brien Siti' for key 'users.users_name_unique' (Connection: mysql, SQL: insert into `users` values (Siti))",
            "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry [disaring] for key 'users.users_name_unique'",
        ];
        yield 'MySQL quotes the value and the column' => [
            "SQLSTATE[HY000]: General error: 1366 Incorrect integer value: 'Jl. Kenanga 9' for column 'city_id' at row 1",
            "SQLSTATE[HY000]: General error: 1366 Incorrect integer value: [disaring] for column 'city_id' at row 1",
        ];
        yield 'PostgreSQL names the row on the next line' => [
            "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_name_unique\"\nDETAIL:  Key (name)=(Siti) already exists.",
            'SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "users_name_unique"',
        ];
        yield 'a password in an address' => ['redis://toko:rahasia@10.0.0.5:6379 menolak', 'redis://[disaring]@10.0.0.5:6379 menolak'];
    }

    #[DataProvider('texts')]
    public function test_a_text_loses_what_points_at_a_person(string $said, string $sent): void
    {
        $this->assertSame($sent, ErrorReport::text($said));
    }

    public function test_the_release_is_the_commit_checked_out(): void
    {
        $git = sys_get_temp_dir().'/'.uniqid('git');
        $commit = str_repeat('ab12', 10);

        try {
            $this->assertNull(ErrorReport::release($git));

            File::ensureDirectoryExists("{$git}/refs/heads");
            File::put("{$git}/HEAD", "{$commit}\n");
            $this->assertSame('ab12ab12ab12', ErrorReport::release($git));

            File::put("{$git}/HEAD", "ref: refs/heads/staging\n");
            File::put("{$git}/packed-refs", "# pack-refs\n{$commit} refs/heads/staging\n");
            $this->assertSame('ab12ab12ab12', ErrorReport::release($git));

            File::put("{$git}/refs/heads/staging", str_repeat('cd34', 10)."\n");
            $this->assertSame('cd34cd34cd34', ErrorReport::release($git));
        } finally {
            File::deleteDirectory($git);
        }
    }

    private function failWith(callable $action): void
    {
        Route::post('/gagal/{token}', $action)->middleware('web');

        $this->actingAs(User::factory()->create(['email' => 'pembeli@contoh.id', 'first_name' => 'Pembeli Siti']))
            ->withHeaders(['Authorization' => 'Bearer 12|rahasiatoken', 'Referer' => 'https://toko.test/?q=Siti'])
            ->withCookie('ingat', 'rahasia')
            ->post('/gagal/3f9a1c0b7e2d4f5a6b7c8d9e0f1a2b3c4d5e6f70?email='.self::BUYER['email'].'&signature=abc', self::BUYER);
    }

    private function onlyReport(): string
    {
        $this->assertCount(1, $this->sentry->events);

        return $this->payload($this->sentry->events[0]);
    }

    private function payload(Event $event): string
    {
        // The lines of our own source around each frame are not data; this file's hold the examples.
        foreach ($event->getExceptions() as $exception) {
            foreach ($exception->getStacktrace()?->getFrames() ?? [] as $frame) {
                $frame->setPreContext([])->setPostContext([])->setContextLine(null);
            }
        }

        return stripslashes((new PayloadSerializer(new Options))->serialize($event));
    }

    private function assertNamesNobody(string $sent): void
    {
        $private = [...self::BUYER, 'pembeli@contoh.id', 'Pembeli Siti', 'rahasiatoken', 'signature', '3f9a1c0b7e2d', '127.0.0.1'];

        foreach ($private as $detail) {
            $this->assertStringNotContainsStringIgnoringCase((string) $detail, $sent);
        }
    }
}
