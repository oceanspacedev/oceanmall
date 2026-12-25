<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * Keeps a slow courier or payment API from taking the whole shop down. Every
 * provider client starts its requests with http() (ProviderGateTest refuses a
 * bare Http:: call in app/) and names the service it asks: Komerce answers its
 * tariffs and its payments on one host, and slow tariffs must not stop payments.
 *
 * For a page or API request:
 * - at most provider-gate.max_waiting requests wait for one service, and twice
 *   that for all services together; the next one is refused at once
 *   (ProviderBusy) instead of holding one more web worker;
 * - a read waits provider-gate.read_seconds at most, and once a request lost
 *   that long on unanswered reads, the next one fails with the last error
 *   instead of asking the service again.
 *
 * Queue workers, commands and provider webhooks are never limited: they hold no
 * shopper's page, and a refused payment callback could leave a paid order unpaid.
 */
final readonly class ProviderGate
{
    /** Request option of a POST that only reads, such as a tariff quote. */
    public const string READS = 'provider_reads';

    /** Request attribute: service => [seconds lost on unanswered reads, the last error]. */
    private const string LOST = 'provider_gate.lost';

    private function __construct(private string $service) {}

    public static function http(string $service): PendingRequest
    {
        return Http::withMiddleware(new self($service));
    }

    public function __invoke(callable $handler): Closure
    {
        return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            if (! self::guards()) {
                return $handler($request, $options);
            }

            $timeout = (float) ($options['timeout'] ?? 0) ?: 60.0;
            $reads = in_array($request->getMethod(), ['GET', 'HEAD'], true) || ($options[self::READS] ?? false) === true;

            [$lost, $lastError] = request()->attributes->get(self::LOST, [])[$this->service] ?? [0.0, null];

            if ($reads) {
                $left = (float) config('provider-gate.read_seconds') - $lost;

                if ($left < 1 && $lastError !== null) {
                    throw $lastError;
                }

                $options['timeout'] = $timeout = min($timeout, $left);
            }

            $places = $this->takePlaces((int) ceil($timeout) + 5);

            if ($places === null) {
                $this->tellStaff();

                throw new ProviderBusy($request);
            }

            $started = microtime(true);
            $failed = function (Throwable $e) use ($places, $started, $lost, $reads): PromiseInterface {
                self::release($places);

                // A read may still look up what became of a write that got no answer.
                if ($reads) {
                    request()->attributes->set(self::LOST, [
                        ...request()->attributes->get(self::LOST, []),
                        $this->service => [$lost + microtime(true) - $started, $e],
                    ]);
                }

                return Create::rejectionFor($e);
            };

            try {
                return $handler($request, $options)->then(
                    static function (mixed $response) use ($places): mixed {
                        self::release($places);

                        return $response;
                    },
                    $failed,
                );
            } catch (Throwable $e) {
                return $failed($e);
            }
        };
    }

    private static function guards(): bool
    {
        // Only a request the router matched has a route: not a command, not a queued job.
        return request()->route() !== null && ! request()->routeIs('webhooks.*');
    }

    /**
     * One place of the service and one of all services, null when either is
     * full. A worker that dies keeps its places until $seconds have passed.
     *
     * @return list<Lock>|null
     */
    private function takePlaces(int $seconds): ?array
    {
        $max = (int) config('provider-gate.max_waiting');

        if ($max === 0) {
            return [];
        }

        $own = self::place($this->service, $max, $seconds);
        $shared = $own === null ? null : self::place('all', 2 * $max, $seconds);

        if ($own === null || $shared === null) {
            $own?->release();

            return null;
        }

        return [$own, $shared];
    }

    private static function place(string $of, int $places, int $seconds): ?Lock
    {
        for ($place = 1; $place <= $places; $place++) {
            $lock = Cache::lock("provider-gate:{$of}:{$place}", $seconds);

            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    /**
     * Never throws: the provider has answered, and an error here would tell the
     * caller it did not. A place that cannot be given back lapses by itself.
     *
     * @param  list<Lock>  $places
     */
    private static function release(array $places): void
    {
        foreach ($places as $place) {
            rescue(static fn (): bool => $place->release());
        }
    }

    private function tellStaff(): void
    {
        if (Cache::add("provider-gate:{$this->service}:told", true, 60)) {
            Log::warning('Provider calls are refused: too many web workers wait for slow providers.', [
                'service' => $this->service,
                'max_waiting' => config('provider-gate.max_waiting'),
            ]);
        }
    }
}
