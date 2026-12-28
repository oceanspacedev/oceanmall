<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Shipping\DestinationCoordinateResolver;
use App\Shipping\ProviderRequestFailure;
use App\Support\ProviderBusy;
use App\Support\ProviderGate;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Mockery;
use RuntimeException;
use Shopper\Shipping\Exceptions\ShippingException;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * A slow courier or payment API holds only its share of the web workers.
 */
final class ProviderGateTest extends TestCase
{
    private const string COURIER = 'https://courier.example.invalid/rates';

    private const string PAYMENT = 'https://payment.example.invalid/status';

    public function test_a_page_is_refused_at_once_while_other_pages_hold_the_providers_share(): void
    {
        config()->set('provider-gate.max_waiting', 2);
        $seen = [];

        // Each answer of the courier comes only after the next page asked it too.
        Http::fake([
            'courier.example.invalid/*' => function () use (&$seen): mixed {
                $seen[] = 'courier waits';

                if (count($seen) < 5) {
                    $seen[] = $this->ask(self::COURIER);
                }

                return Http::response('ok');
            },
            'payment.example.invalid/*' => Http::response('ok'),
        ]);

        $this->page(function () use (&$seen): void {
            $seen[] = $this->ask(self::COURIER);
        });

        $this->assertSame(['courier waits', 'courier waits', 'refused', 'answered', 'answered'], $seen);

        // Both places are free again.
        $seen = ['', '', '', '', ''];
        $this->page(fn () => $this->assertSame('answered', $this->ask(self::COURIER)));
    }

    public function test_another_provider_is_still_asked_while_one_holds_its_share(): void
    {
        config()->set('provider-gate.max_waiting', 1);
        $payment = null;
        Http::fake([
            'courier.example.invalid/*' => function () use (&$payment): mixed {
                $payment = $this->ask(self::PAYMENT);

                return Http::response('ok');
            },
            'payment.example.invalid/*' => Http::response('ok'),
        ]);

        $this->page(fn () => $this->ask(self::COURIER));

        $this->assertSame('answered', $payment);
    }

    public function test_all_providers_together_hold_twice_the_share_of_one(): void
    {
        config()->set('provider-gate.max_waiting', 1);
        $seen = [];
        Http::fake(function () use (&$seen): mixed {
            if (count($seen) < 2) {
                $seen[] = 'waits';
                $seen[] = $this->ask('https://provider-'.count($seen).'.example.invalid');
            }

            return Http::response('ok');
        });

        $this->page(fn () => $this->ask(self::COURIER));

        // Two services wait: a third, with all its own places free, is refused.
        $this->assertSame(['waits', 'waits', 'refused', 'answered'], $seen);
    }

    public function test_a_refused_call_was_never_sent_is_not_repeated_and_fills_no_log(): void
    {
        config()->set('provider-gate.max_waiting', 1);
        Log::spy();
        $handler = resolve(ExceptionHandler::class);
        $refusal = null;
        $sent = 0;
        Http::fake(['courier.example.invalid/*' => static function () use (&$refusal, &$sent): mixed {
            $sent++;

            foreach ([1, 2] as $_) {
                try {
                    ProviderGate::http(parse_url(self::COURIER, PHP_URL_HOST))->post(self::COURIER);
                } catch (ConnectionException $e) {
                    $refusal = $e;
                }
            }

            return Http::response('ok');
        }]);

        $this->page(fn () => $this->ask(self::COURIER));

        $this->assertNotNull($refusal);
        $this->assertTrue(ProviderRequestFailure::notSent($refusal));
        $this->assertFalse(ProviderRequestFailure::retryable($refusal, 'GET'));
        // The callers take these words for a used-up quota.
        $this->assertDoesNotMatchRegularExpression('/(429|quota|kuota|limit|too many|exhausted)/i', $refusal->getMessage());
        $this->assertSame(1, $sent);
        Log::shouldHaveReceived('warning')->once();

        // Shopper's driver errors keep only the text of their cause.
        $this->assertFalse($handler->shouldReport($refusal));
        $this->assertFalse($handler->shouldReport(ShippingException::apiError('rajaongkir', $refusal->getMessage())));
        $this->assertTrue($handler->shouldReport(ShippingException::apiError('rajaongkir', 'cURL error 28: Operation timed out')));
    }

    public function test_a_failed_call_gives_its_place_back(): void
    {
        config()->set('provider-gate.max_waiting', 1);
        $this->courierFailsOnce();

        $this->page(function (): void {
            $this->assertSame('failed', $this->ask(self::COURIER));
            $this->assertSame('answered', $this->ask(self::COURIER));
        });
    }

    public function test_a_read_waits_ten_seconds_and_a_write_as_long_as_its_client_says(): void
    {
        $waits = [];
        Http::fake(function (Request $request, array $options) use (&$waits): mixed {
            $waits[] = $options['timeout'];

            return Http::response('ok');
        });

        $calls = function (): void {
            ProviderGate::http('courier')->timeout(30)->get(self::COURIER);
            ProviderGate::http('courier')->timeout(5)->get(self::COURIER);
            ProviderGate::http('courier')->timeout(30)->withOptions([ProviderGate::READS => true])->post(self::COURIER);
            ProviderGate::http('courier')->timeout(30)->post(self::COURIER);
        };

        $calls();
        $this->assertEquals([30, 5, 30, 30], $waits, 'a command or a queued job waits as before');

        $waits = [];
        $this->page($calls);
        $this->assertEquals([10, 5, 10, 30], $waits);
    }

    public function test_a_page_that_lost_its_time_on_a_provider_does_not_ask_it_again(): void
    {
        // Any failure uses up a budget of one second: less than a second is left.
        config()->set('provider-gate.read_seconds', 1);
        $this->courierFailsOnce();

        // The second time the courier would answer. The error stays the real one, which is logged.
        $this->page(function (): void {
            $this->assertSame('failed', $this->ask(self::COURIER));
            $this->assertSame('failed', $this->ask(self::COURIER));
            $this->assertSame('answered', $this->ask(self::PAYMENT));
        });

        // The next page starts afresh.
        $this->page(fn () => $this->assertSame('answered', $this->ask(self::COURIER)));
    }

    public function test_a_write_without_an_answer_may_still_be_looked_up(): void
    {
        config()->set('provider-gate.read_seconds', 1);
        $this->courierFailsOnce();

        $this->page(function (): void {
            try {
                ProviderGate::http(parse_url(self::COURIER, PHP_URL_HOST))->post(self::COURIER);
                $this->fail('The booking got an answer.');
            } catch (ConnectionException) {
                $this->assertSame('answered', $this->ask(self::COURIER));
            }
        });
    }

    public function test_a_payment_callback_is_never_refused(): void
    {
        config()->set('provider-gate.max_waiting', 1);
        $depth = 0;
        $inner = null;
        Http::fake(['payment.example.invalid/*' => function () use (&$depth, &$inner): mixed {
            if (++$depth === 1) {
                $inner = $this->ask(self::PAYMENT);
            }

            return Http::response('ok');
        }]);

        $this->page(fn () => $this->ask(self::PAYMENT), 'webhooks.example');

        $this->assertSame('answered', $inner);

        foreach (Route::getRoutes() as $route) {
            if (str_contains($route->uri(), 'webhook')) {
                $this->assertStringStartsWith('webhooks.', (string) $route->getName(), $route->uri());
            }
        }
    }

    public function test_no_cap_when_it_is_set_to_zero(): void
    {
        config()->set('provider-gate.max_waiting', 0);
        Cache::spy();
        Http::fake();

        $this->page(fn () => $this->assertSame('answered', $this->ask(self::COURIER)));

        Cache::shouldNotHaveReceived('lock');
    }

    public function test_every_provider_client_goes_through_the_gate(): void
    {
        $bare = [];

        foreach (Finder::create()->files()->in(app_path())->name('*.php')->notPath('Console')->notName('ProviderGate.php') as $file) {
            if (preg_match('/\bHttp::|Http\\\\Client\\\\Factory|new (\\\\?GuzzleHttp\\\\)?Client\(/', $file->getContents()) === 1) {
                $bare[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $bare, 'Start provider requests with ProviderGate::http(): a bare call can hold every web worker.');
    }

    public function test_an_answer_reaches_the_caller_when_its_place_cannot_be_given_back(): void
    {
        Exceptions::fake();
        Http::fake(['courier.example.invalid/*' => Http::response(['order_no' => 'KOM-1'])]);
        $place = Mockery::mock(Lock::class);
        $place->shouldReceive('get')->andReturn(true);
        $place->shouldReceive('release')->andThrow(new RuntimeException('Redis went away'));
        Cache::shouldReceive('lock')->andReturn($place);
        $booked = null;

        $this->page(function () use (&$booked): void {
            $booked = ProviderGate::http('courier')->post(self::COURIER)->json('order_no');
        });

        $this->assertSame('KOM-1', $booked);
        Exceptions::assertReported(static fn (RuntimeException $e): bool => $e->getMessage() === 'Redis went away');
    }

    public function test_an_address_nobody_looked_up_is_looked_up_the_next_time(): void
    {
        config()->set('provider-gate.max_waiting', 1);
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response([['lat' => '-6.7063', 'lon' => '108.557']])]);
        $pins = [];
        $lookUp = function () use (&$pins): void {
            $pins[] = resolve(DestinationCoordinateResolver::class)
                ->resolve(['city' => 'Kota Cirebon', 'state' => 'Jawa Barat', 'postal_code' => '45134']);
        };
        $othersWait = Cache::lock('provider-gate:nominatim:1', 60);
        $othersWait->get();

        $this->page($lookUp);
        $othersWait->release();
        $this->page($lookUp, 'gate.again');

        $this->assertSame([null, '-6.7063,108.557'], $pins);
    }

    private function page(Closure $calls, string $name = 'gate.page'): void
    {
        Route::get('_gate/'.$name, static function () use ($calls): string {
            $calls();

            return 'page';
        })->name($name);
        Route::getRoutes()->refreshNameLookups();

        $this->withoutExceptionHandling()->get('_gate/'.$name)->assertOk();
    }

    private function ask(string $url): string
    {
        try {
            ProviderGate::http(parse_url($url, PHP_URL_HOST))->get($url);

            return 'answered';
        } catch (ConnectionException $e) {
            return ProviderBusy::causedBy($e) ? 'refused' : 'failed';
        }
    }

    private function courierFailsOnce(): void
    {
        $calls = 0;
        Http::fake([
            'courier.example.invalid/*' => static function (Request $request) use (&$calls): mixed {
                if (++$calls === 1) {
                    throw new ConnectException('cURL error 28: Operation timed out', $request->toPsrRequest(), null, ['errno' => 28, 'request_size' => 90]);
                }

                return Http::response('ok');
            },
            'payment.example.invalid/*' => Http::response('ok'),
        ]);
    }
}
