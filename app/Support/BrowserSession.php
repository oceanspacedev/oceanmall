<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\Middleware\KeepEndedSessionEnded;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\EncryptedStore;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;

/**
 * The browser session a web guest's cart key names (CartOwner::sessionKey(),
 * a keyed hash of the session id). The key counts only while that session
 * is a live guest session in the session store. A login ends the session
 * the browser sent (SessionGuard destroys it and gives the session a new
 * id before it fires Login); so do a sign-out, the session lifetime and an
 * eviction. The store never takes up again an id it does not hold
 * (App\Http\Middleware\StartSession), and a request does not write back a session
 * that ended while it ran (KeepEndedSessionEnded), so a session that ended
 * never comes back to name the carts of its key.
 *
 * Every session driver: the database store is asked for the row (it exists,
 * its last_activity is within session.lifetime, its user_id is null); any
 * other store (Redis and Memcached in production, file, array in tests) is
 * read through its handler, which applies its own expiry (TTL, file age),
 * and the payload must carry no sign-in (no login_* key of a guard). A
 * cookie session lives in the browser: its store sees only what the
 * request carried.
 */
final class BrowserSession
{
    /**
     * The id of the session the store held when this request loaded it, as
     * the browser sent it: before any new id this request gave the session
     * (a login gives one before it fires Login). Null when the request opened
     * its session (none sent, or one the store did not hold, which
     * App\Http\Middleware\StartSession replaced), or ran outside the web middleware.
     */
    public static function loadedId(): ?string
    {
        return self::guard()?->loadedId();
    }

    /**
     * Whether $id still names a live session nobody signed in to, as the
     * store holds it now. A session this request opened is one: no other
     * request knows its id, so no login elsewhere can have ended it. So is
     * any id outside the web middleware (a console command, a test driving
     * an action itself), where no browser session was loaded.
     */
    public static function isLiveGuest(string $id): bool
    {
        $guard = self::guard();

        if (! $guard instanceof SessionLossGuard || $guard->loadedId() !== $id) {
            return true;
        }

        /** @var array{driver?: string|null, connection?: string|null, table?: string|null, lifetime?: int|string|null} $config */
        $config = (array) config('session');

        if (($config['driver'] ?? null) === 'database') {
            return DB::connection($config['connection'] ?? null)
                ->table((string) ($config['table'] ?? 'sessions'))
                ->where('id', $id)
                ->whereNull('user_id')
                ->where('last_activity', '>=', now()->subMinutes((int) ($config['lifetime'] ?? 120))->getTimestamp())
                ->exists();
        }

        $attributes = self::stored($guard, $id);

        return $attributes !== null && ! self::signedIn($attributes);
    }

    private static function guard(): ?SessionLossGuard
    {
        $guard = app()->bound('request') ? request()->attributes->get(KeepEndedSessionEnded::GUARD) : null;

        return $guard instanceof SessionLossGuard ? $guard : null;
    }

    /**
     * The session the store holds under $id now, decoded as Laravel's
     * session store decodes it (serialization, encryption); null when it
     * holds none.
     *
     * @return array<string, mixed>|null
     */
    private static function stored(SessionLossGuard $guard, string $id): ?array
    {
        $payload = $guard->read($id);

        if (! is_string($payload) || $payload === '') {
            return null;
        }

        $lifetime = (int) config('session.lifetime', 120);
        $handler = new ArraySessionHandler($lifetime);
        $handler->write($id, $payload);
        $name = (string) config('session.cookie');
        $serialization = (string) config('session.serialization', 'php');
        $store = config('session.encrypt')
            ? new EncryptedStore($name, $handler, app('encrypter'), $id, $serialization)
            : new Store($name, $handler, $id, $serialization);
        $store->start();

        return $store->all();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function signedIn(array $attributes): bool
    {
        foreach (array_keys($attributes) as $key) {
            if (str_starts_with((string) $key, 'login_')) {
                return true;
            }
        }

        return false;
    }
}
