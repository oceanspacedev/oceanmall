<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Support\Concerns;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The web buyer's browser: every request carries the same session cookie,
 * and the session is saved in the database, or in a cache store as Redis
 * keeps it.
 */
trait InteractsWithBrowserSession
{
    /** The id of the web buyer's session (inBrowserSession()). */
    protected string $browserSession = '';

    /** Where the web buyer's session is saved (inBrowserSession()). */
    protected string $sessionStore = 'database';

    /**
     * Runs once, right after the store next hands a request the buyer's
     * session: what another request does before this one reaches its route.
     */
    protected ?Closure $afterSessionLoad = null;

    /**
     * @param  'database'|'cache'  $store
     */
    protected function inBrowserSession(string $store = 'database'): void
    {
        $this->sessionStore = $store;
        $loaded = function (string $id): void {
            if ($id === $this->browserSession && ($then = $this->afterSessionLoad) !== null) {
                $this->afterSessionLoad = null;
                $then();
            }
        };

        $this->app['session']->extend($store, fn (Application $app) => $store === 'cache'
            ? new class($app['cache']->store('array'), (int) config('session.lifetime'), $loaded) extends CacheBasedSessionHandler
            {
                public function __construct(mixed $cache, int $minutes, private readonly Closure $loaded)
                {
                    parent::__construct($cache, $minutes);
                }

                public function read($sessionId): string
                {
                    $data = parent::read($sessionId);
                    ($this->loaded)($sessionId);

                    return $data;
                }
            }
            : new class($app['db']->connection(), (string) config('session.table', 'sessions'), (int) config('session.lifetime'), $app, $loaded) extends DatabaseSessionHandler
            {
                public function __construct(mixed $connection, string $table, int $minutes, Application $app, private readonly Closure $loaded)
                {
                    parent::__construct($connection, $table, $minutes, $app);
                }

                public function read($sessionId): string|false
                {
                    $data = parent::read($sessionId);
                    ($this->loaded)($sessionId);

                    return $data;
                }
            });

        config(['session.driver' => $store]);
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');

        // The browser's session, as a first page load stored it: the store
        // takes up no id it does not hold (App\Http\Middleware\StartSession).
        $this->browserSession = Str::random(40);
        $payload = (string) json_encode(['_token' => Str::random(40)]);
        $store === 'cache'
            ? Cache::store('array')->put($this->browserSession, $payload, now()->addMinutes((int) config('session.lifetime')))
            : DB::table('sessions')->insert(['id' => $this->browserSession, 'user_id' => null, 'payload' => base64_encode($payload), 'last_activity' => now()->getTimestamp()]);
        $this->withCookie((string) config('session.cookie'), $this->browserSession);
    }

    /**
     * The session the store holds under this id; null when it holds none.
     *
     * @return array<string, mixed>|null
     */
    protected function storedSession(string $id): ?array
    {
        $payload = $this->sessionStore === 'cache'
            ? Cache::store('array')->get($id)
            : DB::table('sessions')->where('id', $id)->value('payload');

        if (! is_string($payload) || $payload === '') {
            return null;
        }

        return (array) json_decode($this->sessionStore === 'cache' ? $payload : (string) base64_decode($payload), true);
    }

    protected function endStoredSession(string $id): void
    {
        $this->sessionStore === 'cache'
            ? Cache::store('array')->forget($id)
            : DB::table('sessions')->where('id', $id)->delete();
    }

    /**
     * Another tab signs the buyer in: the store holds a new session, which
     * the browser sends from now on. Returns its id.
     */
    protected function storeSignedInSession(User $user): string
    {
        $id = Str::random(40);
        $payload = (string) json_encode(['_token' => Str::random(40), Auth::guard('web')->getName() => $user->id]);

        $this->sessionStore === 'cache'
            ? Cache::store('array')->put($id, $payload, now()->addMinutes((int) config('session.lifetime')))
            : DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'payload' => base64_encode($payload), 'last_activity' => now()->getTimestamp()]);

        return $id;
    }

    /**
     * @param  array<string, mixed>|null  $session
     */
    protected function signsIn(?array $session): bool
    {
        return $session !== null && collect(array_keys($session))->contains(static fn (string $key): bool => str_starts_with($key, 'login_web_'));
    }
}
