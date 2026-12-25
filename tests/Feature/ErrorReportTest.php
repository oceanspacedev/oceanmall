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
use Sentry\Attachment\Attachment;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionMechanism;
use Sentry\Options;
use Sentry\Serializer\PayloadSerializer;
use Sentry\State\Scope;
use Sentry\Tracing\PropagationContext;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Tests\TestCase;

use function Sentry\addBreadcrumb;
use function Sentry\captureException;
use function Sentry\configureScope;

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
        config()->set('kurir.api_key', 'kunci-rahasia-kurir-93');
        Http::fake(['*' => Http::response(['message' => 'Siti Aminah, Jl. Kenanga 9 tidak valid'], 422)]);

        $this->failWith(static function (): void {
            $answer = Http::get('https://api.kurir.test/cari', ['search' => self::BUYER['street'], 'key' => config('kurir.api_key')]);

            report(new RuntimeException('Ditolak dengan kunci '.config('kurir.api_key')));
            $answer->throw();
        });

        $this->assertCount(2, $this->sentry->events);

        foreach ($this->sentry->events as $event) {
            $sent = $this->payload($event);
            $this->assertStringContainsString('api.kurir.test/cari', $sent);
            $this->assertStringNotContainsString('kunci-rahasia-kurir-93', $sent);
            $this->assertNamesNobody($sent);
        }

        $this->assertStringContainsString('status code 422', $this->payload($this->sentry->events[1]));
    }

    /** @return iterable<string, array{array<string, mixed>|string, string, string}> */
    public static function refusals(): iterable
    {
        yield 'after our own words' => [
            ['message' => 'Alamat Jl. Melati 4 untuk Budi ditolak'],
            'Kurir menolak (HTTP 422): Alamat Jl. Melati 4 untuk Budi ditolak (kode 40)',
            'Kurir menolak (HTTP 422): [disaring]',
        ];
        yield 'nothing but the answer' => [
            ['onfail' => ['cerror' => ' Rini%20Putri (0227654321) Blok M ']],
            'Rini%20Putri (0227654321) Blok M',
            '[disaring]',
        ];
        yield 'several, joined' => [
            ['errors' => ['name' => ['Li Wei ditolak'], 'city' => ['Kota Bandung ditolak']]],
            'Ditolak: Kota Bandung ditolak; Li Wei ditolak',
            'Ditolak: [disaring]',
        ];
        yield 'in small letters and shortened' => [
            ['error' => 'Tidak ditemukan: JALAN ANGGREK 29'],
            'Pencarian gagal: tidak ditemukan: jalan ang...',
            'Pencarian gagal: [disaring]',
        ];
        yield 'not JSON' => ["Budi  Santoso,\tJl. Melati 4\nditolak", 'Ditolak: Budi Santoso, Jl. Melati 4', 'Ditolak: [disaring]'];
        yield 'names alone' => [
            ['status' => false, 'errors' => ['destination_name' => ['Budi', 'Santoso'], 'up' => 'Li']],
            'Kurir menolak: Budi Santoso, Li',
            'Kurir menolak: [disaring] [disaring], [disaring]',
        ];
        yield 'short names alone' => [
            ['errors' => ['destination_name' => ['li', 'ng'], 'up' => '李']],
            'Kurir menolak di kota: li ng, 李',
            'Kurir menolak di kota: [disaring] [disaring], [disaring]',
        ];
        yield 'after one of our keys' => [
            ['message' => 'kunci-kurir-93 ditolak untuk Jl. Sudirman No. 1'],
            'Kurir menolak: kunci-kurir-93 ditolak untuk Jl. Sudirman No. 1',
            'Kurir menolak: [disaring]',
        ];
        yield 'codes and references' => [
            ['error_code' => 'INVALID_API_KEY', 'order_id' => 'ORD-20261225-000113', 'url' => 'https://bayar.test/kurir'],
            'Kurir menolak ORD-20261225-000113: INVALID_API_KEY',
            'Kurir menolak ORD-20261225-000113: INVALID_API_KEY',
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_provider_quoting_the_buyer_is_not_repeated(array|string $answer, string $message, string $sent): void
    {
        // A worker books the parcel: nobody is signed in and no form names the receiver.
        Http::fake(['*' => Http::response($answer, 422)]);
        config()->set('kurir.api_key', 'kunci-kurir-93');
        Http::post('https://api.kurir.test/kirim', ['cshptoname' => 'Budi Santoso']);
        report(new RuntimeException($message));

        $this->assertStringContainsString('"value":"'.$sent.'"', $this->onlyReport());
    }

    public function test_the_next_request_starts_without_the_answers_of_this_one(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Alamat Jl. Melati 4 ditolak'], 422)]);
        Http::get('https://api.kurir.test/cari');
        $this->assertSame('[disaring]', ErrorReport::text('Alamat Jl. Melati 4 ditolak'));

        app()->forgetScopedInstances();
        $this->assertSame('Alamat Jl. Melati 4 ditolak', ErrorReport::text('Alamat Jl. Melati 4 ditolak'));
    }

    public function test_what_the_visitor_typed_is_cut_whatever_the_field(): void
    {
        $this->actingAs(User::factory()->create(['first_name' => 'Pembeli', 'last_name' => 'Tetap']));
        request()->replace([
            'q' => 'Jl.Kenanga 9, Blok M',
            'data' => ['ship_to' => 'Li Wei', 'surel' => 'siti.aminah@contoh.com'],
            'names' => array_map(static fn (int $number): string => str_repeat('A', 200).$number, range(1, 400)),
            'components' => [['snapshot' => '{"memo":{"name":"halaman-toko"}}']],
        ]);

        $this->assertSame(
            '[disaring]. [disaring] 9 [disaring]%20[disaring], [disaring] [disaring] di halaman toko.com: [disaring]',
            ErrorReport::text('JL. kenanga 9 Li%20Wei, Siti AMINAH di halaman toko.com: pembeli'),
        );
    }

    public function test_only_what_is_listed_leaves(): void
    {
        configureScope(static function (Scope $scope): void {
            $scope->setUser(['id' => 7, 'username' => 'Siti Aminah'])
                ->setTag('pembeli', 'Siti Aminah')
                ->setTag('command', 'orders:expire-unpaid')
                ->setExtra('alamat', 'Jl. Kenanga 9')
                ->setContext('pesanan', ['nama' => 'Siti Aminah'])
                ->addAttachment(Attachment::fromBytes('pesanan.txt', 'Siti Aminah'))
                ->setPropagationContext(PropagationContext::fromHeaders(
                    '771a43a4192642f0b136d5159a501700-1234567890abcdef-1',
                    'sentry-trace_id=771a43a4192642f0b136d5159a501700,sentry-transaction=Siti%20Aminah',
                ));
        });
        addBreadcrumb('default', 'Pesanan Siti Aminah');
        addBreadcrumb('http', null, ['url' => 'https://api.kurir.test/cari?nama=Siti', 'http.query' => 'nama=Siti Aminah', 'http.response.status_code' => 500]);
        addBreadcrumb('db.sql.query', 'select * from "users" where "users"."id" in ('.implode(', ', range(1001, 1400)).')', ['bindings' => ['Siti Aminah'], 'executionTimeMs' => 3]);

        captureException(new RuntimeException('Gagal'), EventHint::fromArray([
            'mechanism' => new ExceptionMechanism('generic', false, ['nama' => 'Siti Aminah']),
        ]));

        $sent = $this->onlyReport();
        $this->assertNamesNobody($sent);
        $this->assertStringNotContainsString('nama', $sent);
        $this->assertSame([], $this->sentry->events[0]->getAttachments());

        foreach (['orders:expire-unpaid', '771a43a4192642f0b136d5159a501700', 'https://api.kurir.test/cari"', '"handled":false', 'in (...)', 'executionTimeMs'] as $kept) {
            $this->assertStringContainsString($kept, $sent);
        }
    }

    public function test_a_configured_secret_is_cut_whatever_it_looks_like(): void
    {
        config()->set(['kurir.webhook_secret' => 'hanyahuruf', 'kurir.api_key' => 'a+b/c d=9', 'services.surat.key' => 're_abcdefgh', 'kurir.secret_key' => 'abcdefg']);

        $this->assertSame(
            'Kunci [disaring] dan [disaring], [disaring], [disaring] [disaring]',
            ErrorReport::text('Kunci hanyahuruf dan a+b/c d=9, a%2Bb%2Fc%20d%3D9, re_abcdefgh abcdefg'),
        );
    }

    public function test_a_long_text_is_cut_at_a_word_without_holding_the_page(): void
    {
        $long = 'Gagal '.str_repeat('a', 490);
        $this->assertSame("{$long} ...", ErrorReport::text("{$long} siti.aminah@contoh.id"));

        $began = hrtime(true);
        ErrorReport::text(str_repeat('a.', 500_000));
        $this->assertLessThan(500, (hrtime(true) - $began) / 1e6);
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
            "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry for key 'users.users_name_unique'",
        ];
        yield 'MySQL quotes a value with a quote and spaces in it' => [
            "SQLSTATE[HY000]: General error: 1366 Incorrect integer value: 'Jl. for key 'Siti' 9' for column 'city_id' at row 1",
            "SQLSTATE[HY000]: General error: 1366 Incorrect integer value: for column 'city_id' at row 1",
        ];
        yield 'PostgreSQL names the row on the next line' => [
            "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_name_unique\"\nDETAIL:  Key (name)=(Siti) already exists.",
            'SQLSTATE[23505]: Unique violation: 7 ERROR: duplicate key value violates unique constraint "users_name_unique"',
        ];
        yield 'PostgreSQL quotes the value' => [
            'SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type bigint: "column "Siti""',
            'SQLSTATE[22P02]: Invalid text representation: 7 ERROR: invalid input syntax for type bigint:',
        ];
        yield 'PostgreSQL names the column' => [
            'SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column "email" of relation "users" violates not-null constraint',
            'SQLSTATE[23502]: Not null violation: 7 ERROR: null value in column "email" of relation "users" violates not-null constraint',
        ];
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
            ->withHeaders(['User-Agent' => 'AplikasiToko/2 (Siti Aminah; Jl. Kenanga 9)', 'Authorization' => 'Bearer 12|rahasiatoken', 'Referer' => 'https://toko.test/?q=Siti'])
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
        $private = [...self::BUYER, 'pembeli@contoh.id', 'Pembeli Siti', 'AplikasiToko', 'rahasiatoken', 'signature', '3f9a1c0b7e2d', '127.0.0.1'];

        foreach ($private as $detail) {
            $this->assertStringNotContainsStringIgnoringCase((string) $detail, $sent);
        }
    }
}
