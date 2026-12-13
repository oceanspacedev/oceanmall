<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Cart\AddToCart;
use App\Models\Product;
use App\Models\User;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Tests\PostgresRaceTestCase;

/**
 * A web guest's first add in one tab and the sign-in (POST /login) in
 * another tab of the same browser: the cart the add creates becomes the
 * account's. On PostgreSQL with two real PHP processes sharing one database
 * session (cart-race-actor.php web-add / web-login).
 *
 * Laravel gives the session a new id before it fires Login, while the add
 * keyed and held its cart by the id the browser sent (CartOwner::sessionKey()).
 * The login merge therefore holds and searches the browser session the
 * request came with (CartOwner::requestSessionKey()), not the new id:
 *
 *   - an add that commits after the login read the session, before the
 *     merge, is found by its session key;
 *   - an add still writing when the merge starts is waited for at the
 *     browser session's lock, then found the same way.
 *
 * Before (round-25 review, finding 1), the merge held and searched the new
 * session id, and its copy of the session held no cart id: the login
 * succeeded and all three units stayed on the guest cart.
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
        $add = $this->actor(['web-add', (string) $this->shirt->id, $sessionId, '3']);
        $email = $this->buyer->email;
        $login = null;

        // The login has read the session (no cart id yet) and looks the
        // account up: the other tab's add runs to its end there.
        $race = $this->pausedAt(
            static fn (QueryExecuted $query): bool => str_starts_with($query->sql, 'select * from "users"') && in_array($email, $query->bindings, true),
            $add,
            function () use ($sessionId, &$login): void {
                $this->useDatabaseSessions();
                $login = $this->withCookie((string) config('session.cookie'), $sessionId)
                    ->post('/login', ['email' => $this->buyer->email, 'password' => self::PASSWORD]);
            },
        );

        $this->assertTrue($race['paused'], 'The login looked the account up.');
        $this->assertSame(200, $race['actor']['status'] ?? null, 'The add went through: '.$race['actor_output']);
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

        // The add holds the browser session and has created its cart; the
        // login (another tab, same cookie) starts there.
        $race = $this->pausedAt(
            static fn (QueryExecuted $query): bool => DB::transactionLevel() > 0 && str_starts_with($query->sql, 'insert into "sh_carts"'),
            $login,
            fn () => $this->inBrowserSession($sessionId, fn () => resolve(AddToCart::class)->handle($this->shirt, null, 3)),
        );

        $this->assertTrue($race['paused'], 'The add created the session\'s cart.');
        $this->assertSame(302, $race['actor']['status'] ?? null, 'The login went through: '.$race['actor_output']);
        $this->assertSame($this->buyer->id, $race['actor']['user_id'] ?? null);
        $this->assertMatchesRegularExpression('/^select pg_advisory_xact_lock\(/', (string) $race['waited_at'], 'The login merge waits for the add at the browser session it came with: '.$race['actor_output']);

        $this->assertAccountHoldsTheAdd((int) ($race['actor']['cart_id'] ?? 0), $race['actor_output']);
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
