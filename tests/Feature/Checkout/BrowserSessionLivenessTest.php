<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Http\Middleware\KeepEndedSessionEnded;
use App\Support\BrowserSession;
use App\Support\SessionLossGuard;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * BrowserSession::isLiveGuest() on every kind of session store: a web
 * guest's cart key counts only while its session is stored, within its
 * lifetime, and signed in to by nobody. The database store is asked for its
 * row (exists, last_activity, user_id); any other store is read through its
 * handler (its own expiry) and the payload must hold no sign-in.
 */
final class BrowserSessionLivenessTest extends TestCase
{
    use RefreshDatabase;

    private const string CACHE_DRIVER = 'phpunit-cache';

    private string $store = 'database';

    private string $files = '';

    protected function tearDown(): void
    {
        if ($this->files !== '') {
            File::deleteDirectory($this->files);
        }

        parent::tearDown();
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function stores(): array
    {
        return [
            'database' => ['database', false],
            'cache (Redis)' => ['cache', false],
            'cache (Redis), encrypted' => ['cache', true],
            'file' => ['file', false],
        ];
    }

    #[DataProvider('stores')]
    public function test_a_stored_guest_session_within_its_lifetime_is_live(string $store, bool $encrypt): void
    {
        $id = $this->loaded($store, $encrypt, ['_token' => Str::random(40), 'zone_country_code' => 'ID']);

        $this->assertTrue(BrowserSession::isLiveGuest($id));
    }

    #[DataProvider('stores')]
    public function test_a_session_the_store_no_longer_holds_is_not_live(string $store, bool $encrypt): void
    {
        $id = $this->loaded($store, $encrypt, ['_token' => Str::random(40)]);
        $this->forget($id);

        $this->assertFalse(BrowserSession::isLiveGuest($id));
    }

    #[DataProvider('stores')]
    public function test_a_session_past_its_lifetime_is_not_live(string $store, bool $encrypt): void
    {
        $id = $this->loaded($store, $encrypt, ['_token' => Str::random(40)]);
        $this->travel((int) config('session.lifetime') + 1)->minutes();

        $this->assertFalse(BrowserSession::isLiveGuest($id));
    }

    #[DataProvider('stores')]
    public function test_a_session_someone_signed_in_to_is_not_a_guest_session(string $store, bool $encrypt): void
    {
        $id = $this->loaded($store, $encrypt, ['_token' => Str::random(40)]);
        $this->write($id, ['_token' => Str::random(40), Auth::guard('web')->getName() => 7], userId: 7);

        $this->assertFalse(BrowserSession::isLiveGuest($id));
    }

    /**
     * A session this request opened (none sent, or one the store did not
     * hold) is known to no other request: nothing can have ended it.
     */
    public function test_a_session_the_request_opened_is_live(): void
    {
        $this->useStore('database', false);
        $guard = new SessionLossGuard($this->app['session']->driver()->getHandler());
        $guard->read($opened = Str::random(40));
        request()->attributes->set(KeepEndedSessionEnded::GUARD, $guard);

        $this->assertNull($guard->loadedId());
        $this->assertTrue(BrowserSession::isLiveGuest($opened));
    }

    public function test_outside_the_web_middleware_there_is_no_session_to_end(): void
    {
        request()->attributes->remove(KeepEndedSessionEnded::GUARD);

        $this->assertTrue(BrowserSession::isLiveGuest(Str::random(40)));
        $this->assertNull(BrowserSession::loadedId());
    }

    /**
     * A session stored in $store, loaded by this request as StartSession
     * loads it (through the SessionLossGuard KeepEndedSessionEnded puts in).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function loaded(string $store, bool $encrypt, array $attributes): string
    {
        $this->useStore($store, $encrypt);
        $id = Str::random(40);
        $this->write($id, $attributes);

        $guard = new SessionLossGuard($this->app['session']->driver()->getHandler());
        $guard->read($id);
        request()->attributes->set(KeepEndedSessionEnded::GUARD, $guard);
        $this->assertSame($id, $guard->loadedId(), 'The request loaded the stored session.');

        return $id;
    }

    private function useStore(string $store, bool $encrypt): void
    {
        $this->store = $store;
        config(['session.encrypt' => $encrypt]);

        if ($store === 'cache') {
            $this->app['session']->extend(self::CACHE_DRIVER, static fn (Application $app): CacheBasedSessionHandler => new CacheBasedSessionHandler($app['cache']->store('array'), (int) config('session.lifetime')));
        }

        if ($store === 'file') {
            $this->files = storage_path('framework/testing/sessions-'.Str::random(8));
            File::ensureDirectoryExists($this->files);
            config(['session.files' => $this->files]);
        }

        config(['session.driver' => $store === 'cache' ? self::CACHE_DRIVER : $store]);
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
    }

    /**
     * Writes the session as the store's own handler writes it.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function write(string $id, array $attributes, ?int $userId = null): void
    {
        $payload = (string) json_encode($attributes);

        if (config('session.encrypt')) {
            $payload = app('encrypter')->encrypt($payload);
        }

        if ($this->store === 'database') {
            DB::table('sessions')->updateOrInsert(['id' => $id], [
                'user_id' => $userId,
                'payload' => base64_encode($payload),
                'last_activity' => now()->getTimestamp(),
            ]);

            return;
        }

        $this->app['session']->driver()->getHandler()->write($id, $payload);
    }

    private function forget(string $id): void
    {
        $this->store === 'cache'
            ? Cache::store('array')->forget($id)
            : $this->app['session']->driver()->getHandler()->destroy($id);
    }
}
