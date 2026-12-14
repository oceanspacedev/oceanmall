<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Cart\AddToCart;
use App\Models\Product;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Tests\PostgresRaceTestCase;

/**
 * Two first adds in one web guest's browser session (two tabs, or a double
 * submit) share one cart. A web guest has no X-Cart-Token: the session is
 * the owner, and the session is read when a request starts and saved when
 * it ends. On PostgreSQL with two real PHP processes sharing one database
 * session (PostgresRaceTestCase; the second is cart-race-actor.php web-add):
 *
 *   - the first add holds the browser session (CartLock::holdBrowserSession())
 *     while it creates the cart; the second waits there, then finds that
 *     cart by its session key (CartOwner) and adds to it;
 *   - both requests save the same cart id: reopening the session shows all
 *     four units.
 *
 * Before, each request read a session without a cart, created one and saved
 * its own id: the one and the three units were stored in two carts, and
 * the session showed only one of them (round-24 review, finding 1).
 */
final class WebGuestFirstAddPostgresTest extends PostgresRaceTestCase
{
    private Product $shirt;

    public function test_two_first_adds_of_one_browser_session_share_one_cart(): void
    {
        $this->catalog();
        $sessionId = Str::random(40);
        $this->inBrowserSession($sessionId, static fn (): null => null);
        $add = $this->actor(['web-add', (string) $this->shirt->id, $sessionId, '3']);

        $race = $this->pausedAt(
            static fn (QueryExecuted $query): bool => DB::transactionLevel() > 0 && str_starts_with($query->sql, 'insert into "sh_carts"'),
            $add,
            fn () => $this->inBrowserSession($sessionId, fn () => resolve(AddToCart::class)->handle($this->shirt, null, 1)),
        );

        $this->assertTrue($race['paused'], 'The first add created the session\'s cart.');
        $this->assertSame(200, $race['actor']['status'] ?? null, 'The second add went through: '.$race['actor_output']);
        $this->assertMatchesRegularExpression('/^select pg_advisory_xact_lock\(/', (string) $race['waited_at'], 'The second add waits for the first at the browser session: '.$race['actor_output']);

        $carts = Cart::query()->whereNull('customer_id')->whereNull('completed_at')->get();
        $this->assertCount(1, $carts, 'One cart for the session: '.$race['actor_output']);
        $this->assertSame($carts->sole()->id, $race['actor']['cart_id'] ?? null, 'The second add saved the same cart.');

        $held = $this->inBrowserSession($sessionId, static fn (): mixed => session()->get((string) config('shopper.cart.session.key', 'shopper_cart')));
        $this->assertSame($carts->sole()->id, (int) $held, 'Reopening the session shows that cart.');
        $this->assertSame(4, (int) $carts->sole()->lines()->sum('quantity'), 'Both adds are in it: one unit and three.');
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
        config(['session.driver' => 'database']);
        $this->app['session']->forgetDrivers();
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
    }
}
