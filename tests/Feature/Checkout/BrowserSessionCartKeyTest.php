<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use App\Models\User;
use App\Support\CartOwner;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * A web guest's cart is found and created under the browser session's owner
 * key (CartOwner::sessionKey(), a keyed hash of the session id). The key
 * counts only while the session it names is a live guest session in the
 * session store (App\Support\BrowserSession), and the store never takes up
 * an id it does not hold (App\Http\Middleware\StartSession).
 *
 * Before (round-26 review):
 *
 *   - finding 1: a login in another tab ended the browser session while an
 *     add was still validating its product; the add then created a guest
 *     cart under the ended session's key, answered success, and the account
 *     the browser now signs in to never saw it;
 *   - finding 2: Laravel takes up any id a cookie names, and the store
 *     writes an expired session back under it. A retained cookie of an
 *     expired guest session (after a page load, the session even looks
 *     live again) named the first shopper's guest cart: another shopper's
 *     login adopted it, and a guest page showed it.
 *
 * Sessions stored in the database, or in a cache store as Redis keeps them
 * (production); the other tab is played inside this request (SQLite has
 * one session). WebLoginMergePostgresTest replays finding 1 with two
 * processes.
 */
final class BrowserSessionCartKeyTest extends TestCase
{
    use RefreshDatabase;

    private const string PRODUCT_CHECK = 'select count(*) as "aggregate" from "sh_products"';

    private const string CACHE_DRIVER = 'phpunit-cache';

    private Product $shirt;

    private User $buyer;

    private string $store = 'database';

    protected function setUp(): void
    {
        parent::setUp();

        $currency = $this->sellInRupiah();
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);

        $this->shirt = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        Price::query()->create(['priceable_type' => $this->shirt->getMorphClass(), 'priceable_id' => $this->shirt->id, 'amount' => 50000, 'currency_id' => $currency->id]);
        $this->shirt->mutateStock($inventory->id, 10);
        $this->shirt = $this->shirt->fresh();
        $this->buyer = User::factory()->create();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function stores(): array
    {
        return ['database store' => ['database'], 'cache store (Redis)' => ['cache']];
    }

    #[DataProvider('stores')]
    public function test_an_add_whose_browser_session_a_login_ended_before_it_held_the_session_is_refused_and_writes_nothing(string $store): void
    {
        $this->useStore($store);
        $sessionId = $this->storeGuestSession();
        $signedIn = null;

        // Another tab signs in while the add validates its product: the
        // login ends the browser session (SessionGuard gives the session a
        // new id and destroys the old one) and finds no cart to adopt.
        $this->onceQuery(self::PRODUCT_CHECK, function () use ($sessionId, &$signedIn): void {
            $this->endSession($sessionId);
            $signedIn = $this->storeSession(Str::random(40), ['_token' => Str::random(40), Auth::guard('web')->getName() => $this->buyer->id], userId: $this->buyer->id);
        });

        $response = $this->fromBrowser($sessionId)->post(route('shop.cart.add'), ['product_id' => $this->shirt->id, 'quantity' => 3]);

        $this->assertIsString($signedIn, 'The other tab signed in while the add ran.');
        $response->assertRedirect();
        $response->assertSessionHasErrors(['cart' => __('Sesi belanjamu baru saja berganti di tab lain, misalnya karena masuk akun. Coba lagi.')]);
        $this->assertNull($response->getCookie((string) config('session.cookie')), 'The browser keeps the session the login gave it.');
        $this->assertSame(0, Cart::query()->count(), 'No cart is made under the ended session.');
        $this->assertSame(0, CartLine::query()->count(), 'No line is written.');
        $this->assertFalse($this->sessionExists($sessionId), 'The ended session is not stored again.');

        // The browser's next add comes with the signed-in session: it reaches the account's cart.
        $this->fromBrowser($signedIn)->post(route('shop.cart.add'), ['product_id' => $this->shirt->id, 'quantity' => 3])
            ->assertSessionHasNoErrors();
        $account = Cart::query()->where('customer_id', $this->buyer->id)->sole();
        $this->assertSame(3, (int) $account->lines()->sum('quantity'));
    }

    #[DataProvider('stores')]
    public function test_an_add_of_a_live_guest_session_creates_the_session_cart(string $store): void
    {
        $this->useStore($store);
        $sessionId = $this->storeGuestSession();

        $response = $this->fromBrowser($sessionId)->post(route('shop.cart.add'), ['product_id' => $this->shirt->id, 'quantity' => 2]);

        $response->assertSessionHasNoErrors();
        $this->assertSame($sessionId, $response->getCookie((string) config('session.cookie'))?->getValue());
        $cart = Cart::query()->sole();
        $this->assertNull($cart->customer_id);
        $this->assertSame(CartOwner::sessionKey($sessionId), data_get($cart->metadata, 'session_key'));
        $this->assertSame(2, (int) $cart->lines()->sum('quantity'));
    }

    #[DataProvider('stores')]
    public function test_a_login_with_the_cookie_of_an_expired_guest_session_adopts_nothing_of_its_cart(string $store): void
    {
        $this->useStore($store);
        [$sessionId, $guest] = $this->expiredGuestSessionWithCart();

        $this->fromBrowser($sessionId)->post('/login', ['email' => $this->buyer->email, 'password' => 'password'])
            ->assertRedirect();

        $this->assertAuthenticatedAs($this->buyer);
        $this->assertTheExpiredCartStaysUnclaimed($guest);
    }

    /**
     * The realistic form of the same: the second shopper opens the sign-in
     * page first. Before, the page load wrote the expired session back under
     * the same id (the database store updates the row it read, a cache store
     * puts it again), so the sign-in found a live guest session that named
     * the old cart.
     */
    #[DataProvider('stores')]
    public function test_a_login_after_a_page_load_with_the_cookie_of_an_expired_guest_session_adopts_nothing_of_its_cart(string $store): void
    {
        $this->useStore($store);
        [$sessionId, $guest] = $this->expiredGuestSessionWithCart();

        $page = $this->fromBrowser($sessionId)->get('/login');
        $page->assertOk();
        $issued = (string) $page->getCookie((string) config('session.cookie'))?->getValue();

        $this->assertNotSame('', $issued);
        $this->assertNotSame($sessionId, $issued, 'The store issues a new session, never the expired one again.');
        $this->assertFalse($this->sessionLive($sessionId), 'The expired session is not written back.');

        $this->fromBrowser($issued)->post('/login', ['email' => $this->buyer->email, 'password' => 'password'])
            ->assertRedirect();

        $this->assertAuthenticatedAs($this->buyer);
        $this->assertTheExpiredCartStaysUnclaimed($guest);
    }

    /**
     * A cookie naming a session the store no longer holds at all (garbage
     * collected, evicted from Redis) is the same as an expired one.
     */
    #[DataProvider('stores')]
    public function test_a_login_with_the_cookie_of_a_session_the_store_no_longer_holds_adopts_nothing_of_its_cart(string $store): void
    {
        $this->useStore($store);
        [$sessionId, $guest] = $this->expiredGuestSessionWithCart();
        $this->endSession($sessionId);

        $this->fromBrowser($sessionId)->post('/login', ['email' => $this->buyer->email, 'password' => 'password'])
            ->assertRedirect();

        $this->assertAuthenticatedAs($this->buyer);
        $this->assertTheExpiredCartStaysUnclaimed($guest);
    }

    #[DataProvider('stores')]
    public function test_a_guest_page_with_the_cookie_of_an_expired_session_shows_nothing_of_its_cart(string $store): void
    {
        $this->useStore($store);
        [$sessionId] = $this->expiredGuestSessionWithCart();

        $response = $this->fromBrowser($sessionId)->get(route('shop.cart'));

        $response->assertOk()->assertInertia(static fn ($page) => $page->where('cart', null)->where('shop.cart_count', 0));
        $this->assertNotSame($sessionId, $response->getCookie((string) config('session.cookie'))?->getValue());
    }

    /**
     * Shopper's /cpanel routes start the session with a middleware list of
     * their own: a page there with the cookie of an expired guest session
     * gets a new session too, so it cannot bring the old one back for the
     * storefront.
     */
    #[DataProvider('stores')]
    public function test_a_cpanel_page_with_the_cookie_of_an_expired_session_does_not_bring_it_back(string $store): void
    {
        $this->useStore($store);
        [$sessionId] = $this->expiredGuestSessionWithCart();

        $page = $this->fromBrowser($sessionId)->get(route('shopper.login'));

        $this->assertLessThan(400, $page->getStatusCode());
        $this->assertNotSame($sessionId, $page->getCookie((string) config('session.cookie'))?->getValue());
        $this->assertFalse($this->sessionLive($sessionId), 'The expired session is not written back.');

        $this->fromBrowser($sessionId)->get(route('shop.cart'))
            ->assertOk()
            ->assertInertia(static fn ($page) => $page->where('cart', null)->where('shop.cart_count', 0));
    }

    /**
     * The login still adopts what a first add in another tab created under
     * the live guest session the browser sent (the session's key, its id
     * before SessionGuard gave it a new one).
     */
    #[DataProvider('stores')]
    public function test_a_login_adopts_the_cart_created_under_the_live_guest_session_it_came_with(string $store): void
    {
        $this->useStore($store);
        $sessionId = $this->storeGuestSession();
        $this->fromBrowser($sessionId)->post(route('shop.cart.add'), ['product_id' => $this->shirt->id, 'quantity' => 2])
            ->assertSessionHasNoErrors();
        $guest = Cart::query()->sole();
        // The login's copy of the session names no cart: the add saved it after the login read it.
        $this->storeGuestSession($sessionId);

        $this->fromBrowser($sessionId)->post('/login', ['email' => $this->buyer->email, 'password' => 'password'])
            ->assertRedirect();

        $this->assertSame((int) $this->buyer->id, (int) $guest->fresh()->customer_id, 'The account adopted the session\'s cart.');
        $this->assertSame(2, (int) $guest->lines()->sum('quantity'));
    }

    /**
     * Every storefront request, not only checkout: a session another tab
     * ended while the request ran (a sign-in or sign-out) is not written back
     * under its old id (a cache store would store it again), and the answer
     * hands the browser no session cookie, so the browser keeps the session
     * it holds now.
     */
    #[DataProvider('stores')]
    public function test_a_storefront_request_does_not_store_again_a_session_that_ended_while_it_ran(string $store): void
    {
        $this->useStore($store);
        $sessionId = $this->storeGuestSession();
        $this->onceQuery('select', function () use ($sessionId): void {
            $this->endSession($sessionId);
        });

        $response = $this->fromBrowser($sessionId)->get(route('shop.cart'));

        $response->assertOk();
        $this->assertNull($response->getCookie((string) config('session.cookie')), 'The browser keeps the session it holds now.');
        $this->assertFalse($this->sessionExists($sessionId), 'The ended session is not stored again.');
    }

    /**
     * @return array{0: string, 1: Cart} The expired session's id and the guest cart its first add created
     */
    private function expiredGuestSessionWithCart(): array
    {
        $sessionId = Str::random(40);
        $guest = Cart::query()->create([
            'currency_code' => 'IDR',
            'metadata' => ['session_key' => CartOwner::sessionKey($sessionId)],
        ]);
        $guest->lines()->create(['purchasable_type' => $this->shirt->getMorphClass(), 'purchasable_id' => $this->shirt->id, 'quantity' => 2, 'unit_price_amount' => 50000]);
        $this->storeSession($sessionId, ['_token' => Str::random(40), (string) config('shopper.cart.session.key', 'shopper_cart') => $guest->id]);

        // The guest left; the session outlived its lifetime (the cart did not).
        $this->travel((int) config('session.lifetime') + 5)->minutes();

        return [$sessionId, $guest];
    }

    private function assertTheExpiredCartStaysUnclaimed(Cart $guest): void
    {
        $guest->refresh();
        $this->assertNull($guest->customer_id, 'The expired session\'s cart is not adopted.');
        $this->assertSame(2, (int) $guest->lines()->sum('quantity'));
        $this->assertSame(0, Cart::query()->where('customer_id', $this->buyer->id)->count(), 'The account has no cart of the old session.');
    }

    /**
     * @param  'database'|'cache'  $store
     */
    private function useStore(string $store): void
    {
        $this->store = $store;

        if ($store === 'cache') {
            $this->app['session']->extend(self::CACHE_DRIVER, static fn (Application $app): CacheBasedSessionHandler => new CacheBasedSessionHandler($app['cache']->store('array'), (int) config('session.lifetime')));
        }

        config(['session.driver' => $store === 'cache' ? self::CACHE_DRIVER : 'database']);
    }

    private function storeGuestSession(?string $id = null): string
    {
        return $this->storeSession($id ?? Str::random(40), ['_token' => Str::random(40), 'zone_country_code' => 'ID']);
    }

    /**
     * A session as the store keeps it (JSON, config session.serialization).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function storeSession(string $id, array $attributes, ?int $userId = null): string
    {
        $payload = (string) json_encode($attributes);

        if ($this->store === 'cache') {
            Cache::store('array')->put($id, $payload, (int) config('session.lifetime') * 60);

            return $id;
        }

        DB::table('sessions')->updateOrInsert(['id' => $id], [
            'user_id' => $userId,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => base64_encode($payload),
            'last_activity' => now()->getTimestamp(),
        ]);

        return $id;
    }

    private function endSession(string $id): void
    {
        $this->store === 'cache'
            ? Cache::store('array')->forget($id)
            : DB::table('sessions')->where('id', $id)->delete();
    }

    private function sessionExists(string $id): bool
    {
        return $this->store === 'cache'
            ? Cache::store('array')->has($id)
            : DB::table('sessions')->where('id', $id)->exists();
    }

    /**
     * Whether the store holds $id as a session it would load now (not expired).
     */
    private function sessionLive(string $id): bool
    {
        if ($this->store === 'cache') {
            return Cache::store('array')->has($id);
        }

        return DB::table('sessions')->where('id', $id)
            ->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime'))->getTimestamp())
            ->exists();
    }

    /**
     * The next request, sent as the browser sends it: with this session's
     * cookie only, the session read from the store (nothing kept in memory
     * from the request before).
     */
    private function fromBrowser(string $sessionId): self
    {
        $this->defaultCookies = [];
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app['auth']->forgetGuards();

        return $this->withCookie((string) config('session.cookie'), $sessionId);
    }

    /**
     * Runs $then once, right after the first query starting with $sql.
     */
    private function onceQuery(string $sql, Closure $then): void
    {
        $done = false;

        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use ($sql, $then, &$done): void {
            if (! $done && str_starts_with($query->sql, $sql)) {
                $done = true;
                $then();
            }
        });
    }
}
