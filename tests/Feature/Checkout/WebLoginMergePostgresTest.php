<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use App\Models\User;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Tests\PostgresRaceTestCase;

/**
 * A web guest's first add in one tab and the sign-in (POST /login) in
 * another tab of the same browser: the add either reaches the account or
 * writes nothing and asks the buyer to try again. On PostgreSQL with two
 * real PHP processes, both requests sent with the browser's session cookie
 * (database sessions, as stored in production; cart-race-actor.php
 * web-post-add / web-login).
 *
 * Laravel destroys the session the browser sent and gives the session a new
 * id before it fires Login. The add keys and holds its cart by the session
 * the browser sent (CartOwner::sessionKey()), and the login merge holds and
 * searches that session (CartOwner::loadedSessionKey(): the session the
 * login loaded, as the store held it), then:
 *
 *   - an add that commits after the login read the session, before the
 *     merge, is found by its session key;
 *   - an add still writing when the merge starts is waited for at the
 *     browser session's lock, then found the same way;
 *   - an add that reaches the browser session's lock after the login ended
 *     the session finds it ended (BrowserSession::isLiveGuest(), checked
 *     once the key is held) and writes nothing: no cart, no line, the
 *     `cart` error, and no session cookie, so the browser's next add comes
 *     with the signed-in session and reaches the account's cart.
 *
 * Before (round-25 review, finding 1), the merge held and searched the new
 * session id; before round 27 (round-26 review, finding 1), an add that
 * reached the key after the login created a guest cart under the ended
 * session, answered success, and the account never saw it.
 */
final class WebLoginMergePostgresTest extends PostgresRaceTestCase
{
    private const string PASSWORD = 'password';

    private Product $shirt;

    private User $buyer;

    public function test_a_first_add_committed_while_the_login_authenticates_is_merged_into_the_account(): void
    {
        $this->catalog();
        $sessionId = Str::random(40);
        $this->inBrowserSession($sessionId, static fn (): null => null);
        $add = $this->actor(['web-post-add', (string) $this->shirt->id, $sessionId, '3']);
        $email = $this->buyer->email;
        $login = null;

        // The login has read the session (no cart id yet) and looks the
        // account up: the other tab's add runs to its end there.
        $race = $this->pausedAt(
            static fn (QueryExecuted $query): bool => str_starts_with($query->sql, 'select * from "users"') && in_array($email, $query->bindings, true),
            $add,
            function () use ($sessionId, &$login): void {
                $login = $this->fromBrowser($sessionId)
                    ->post('/login', ['email' => $this->buyer->email, 'password' => self::PASSWORD]);
            },
        );

        $this->assertTrue($race['paused'], 'The login looked the account up.');
        $this->assertSame(302, $race['actor']['status'] ?? null, 'The add went through: '.$race['actor_output']);
        $this->assertSame([], $race['actor']['errors'] ?? null, 'The add was not refused: '.$race['actor_output']);
        $this->assertInstanceOf(TestResponse::class, $login);
        $login->assertRedirect();
        $this->assertAuthenticatedAs($this->buyer);

        $this->assertAccountHoldsTheAdd((int) ($race['actor']['cart_id'] ?? 0), $race['actor_output']);
        $this->assertSame(
            (int) $race['actor']['cart_id'],
            (int) $this->inBrowserSession((string) $login->getCookie((string) config('session.cookie'))?->getValue(), static fn (): mixed => session()->get((string) config('shopper.cart.session.key', 'shopper_cart'))),
            'The signed-in session holds the account\'s cart.',
        );
    }

    public function test_the_login_waits_for_a_first_add_of_its_browser_session_and_merges_its_cart(): void
    {
        $this->catalog();
        $sessionId = Str::random(40);
        $this->inBrowserSession($sessionId, static fn (): null => null);
        $login = $this->actor(['web-login', $sessionId, $this->buyer->email, self::PASSWORD]);

        $add = null;

        // The add holds the browser session and has created its cart; the
        // login (another tab, same cookie) starts there.
        $race = $this->pausedAt(
            static fn (QueryExecuted $query): bool => DB::transactionLevel() > 0 && str_starts_with($query->sql, 'insert into "sh_carts"'),
            $login,
            function () use ($sessionId, &$add): void {
                $add = $this->fromBrowser($sessionId)->post(route('shop.cart.add'), ['product_id' => $this->shirt->id, 'quantity' => 3]);
            },
        );

        $this->assertTrue($race['paused'], 'The add created the session\'s cart.');
        $this->assertInstanceOf(TestResponse::class, $add);
        $add->assertSessionHasNoErrors();
        $this->assertSame(302, $race['actor']['status'] ?? null, 'The login went through: '.$race['actor_output']);
        $this->assertSame($this->buyer->id, $race['actor']['user_id'] ?? null);
        $this->assertMatchesRegularExpression('/^select pg_advisory_xact_lock\(/', (string) $race['waited_at'], 'The login merge waits for the add at the browser session it came with: '.$race['actor_output']);

        $this->assertAccountHoldsTheAdd((int) ($race['actor']['cart_id'] ?? 0), $race['actor_output']);
    }

    public function test_an_add_that_reaches_the_browser_session_after_the_login_ended_it_writes_nothing(): void
    {
        $this->catalog();
        $sessionId = Str::random(40);
        $this->inBrowserSession($sessionId, static fn (): null => null);
        $login = $this->actor(['web-login', $sessionId, $this->buyer->email, self::PASSWORD]);
        $add = null;

        // The add has read the session and validates its product, holding
        // nothing: the login (another tab, same cookie) runs to its end
        // there, and finds no cart to adopt.
        $race = $this->pausedAt(
            static fn (QueryExecuted $query): bool => DB::transactionLevel() === 0 && str_starts_with($query->sql, 'select count(*) as "aggregate" from "sh_products"'),
            $login,
            function () use ($sessionId, &$add): void {
                $add = $this->fromBrowser($sessionId)->post(route('shop.cart.add'), ['product_id' => $this->shirt->id, 'quantity' => 3]);
            },
        );

        $this->assertTrue($race['paused'], 'The add reached its product check.');
        $this->assertNull($race['waited_at'], 'The login waited for nothing the add held: '.$race['actor_output']);
        $this->assertSame(302, $race['actor']['status'] ?? null, 'The login went through: '.$race['actor_output']);
        $this->assertSame($this->buyer->id, $race['actor']['user_id'] ?? null);
        $this->assertNull($race['actor']['cart_id'] ?? null, 'The login found no cart to adopt: '.$race['actor_output']);

        $this->assertInstanceOf(TestResponse::class, $add);
        $add->assertRedirect();
        $add->assertSessionHasErrors(['cart' => __('Sesi belanjamu baru saja berganti di tab lain, misalnya karena masuk akun. Coba lagi.')]);
        $this->assertNull($add->getCookie((string) config('session.cookie')), 'The answer hands the browser no session: it keeps the signed-in one.');
        $this->assertSame(0, Cart::query()->count(), 'No cart is made under the ended session.');
        $this->assertSame(0, CartLine::query()->count(), 'No line is written.');

        // The browser's next add comes with the signed-in session the login gave it.
        $signedIn = (string) ($race['actor']['session_id'] ?? '');
        $this->assertNotSame('', $signedIn, $race['actor_output']);
        $this->fromBrowser($signedIn)->post(route('shop.cart.add'), ['product_id' => $this->shirt->id, 'quantity' => 3])
            ->assertSessionHasNoErrors();
        $account = Cart::query()->where('customer_id', $this->buyer->id)->whereNull('completed_at')->get();
        $this->assertCount(1, $account, 'The add reached the account\'s cart.');
        $this->assertSame(3, (int) $account->sole()->lines()->sum('quantity'));
    }

    private function assertAccountHoldsTheAdd(int $cartId, string $actorOutput): void
    {
        $this->assertSame(0, Cart::query()->whereNull('customer_id')->count(), 'No guest cart is left behind: '.$actorOutput);
        $account = Cart::query()->where('customer_id', $this->buyer->id)->whereNull('completed_at')->get();
        $this->assertCount(1, $account, 'The account has one open cart: '.$actorOutput);
        $this->assertSame($cartId, $account->sole()->id, 'It is the cart the add created, adopted.');
        $this->assertSame(3, (int) $account->sole()->lines()->sum('quantity'), 'The three units are in it.');
    }

    /**
     * Runs $do in the browser session $id, stored in the database as in
     * production: read when it starts, saved when it ends.
     *
     * @template T
     *
     * @param  Closure(): T  $do
     * @return T
     */
    private function inBrowserSession(string $id, Closure $do): mixed
    {
        $this->useDatabaseSessions();
        $session = $this->app['session']->driver();
        $this->assertInstanceOf(Store::class, $session);
        $session->setId($id);
        $session->start();

        try {
            return $do();
        } finally {
            $session->save();
        }
    }

    /**
     * The next request, sent as the browser sends it: with this session's
     * cookie only, the session read from the database store.
     */
    private function fromBrowser(string $sessionId): self
    {
        $this->useDatabaseSessions();
        $this->defaultCookies = [];

        return $this->withCookie((string) config('session.cookie'), $sessionId);
    }

    /**
     * Sessions stored in the database, as in production. The guard is
     * built again too: it keeps the session store it was made with, and the
     * login must give the request's session its new id (SessionGuard).
     */
    private function useDatabaseSessions(): void
    {
        config(['session.driver' => 'database']);
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app['auth']->forgetGuards();
    }

    private function catalog(): void
    {
        $currency = $this->sellInRupiah();
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);

        $this->shirt = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        Price::query()->create(['priceable_type' => $this->shirt->getMorphClass(), 'priceable_id' => $this->shirt->id, 'amount' => 50000, 'currency_id' => $currency->id]);
        $this->shirt->mutateStock($inventory->id, 10);
        // The factory loads the (then empty) prices relation; read the price stored since.
        $this->shirt = $this->shirt->fresh();
        $this->buyer = User::factory()->create();
    }
}
