<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Symfony\Component\Process\Process;
use Tests\PostgresRaceTestCase;

/**
 * A guest token (X-Cart-Token) has one open cart: its first writers look it
 * up or create it one at a time (CartLock::holdGuestToken(), held until the
 * writer commits). On PostgreSQL with two real sessions
 * (PostgresRaceTestCase; the second one is cart-race-actor.php):
 *
 *   - An add that starts while a guest Buy Now has created the token's
 *     cart, not yet committed, waits for it and adds to that cart.
 *   - A guest Buy Now that starts while an add has looked the token up and
 *     found nothing waits for the add's cart and acts on it.
 *
 * Before, each saw no cart and created one: the token then named only the
 * newer cart, and what Buy Now had put in the other was unreachable.
 */
final class GuestCartTokenPostgresTest extends PostgresRaceTestCase
{
    private Product $shirt;

    private Product $mug;

    public function test_an_add_waits_for_the_cart_a_guest_buy_now_is_creating(): void
    {
        $this->catalog();
        $token = (string) Str::uuid();
        $add = $this->actor(['guest-add', (string) $this->shirt->id, $token, '3']);

        $race = $this->pausedAt(
            static fn (QueryExecuted $query): bool => DB::transactionLevel() > 0 && str_starts_with($query->sql, 'insert into "sh_carts"'),
            $add,
            fn () => $this->withHeader('X-Cart-Token', $token)
                ->postJson('/api/v1/cart/buy-now', ['product_id' => $this->mug->id, 'quantity' => 1, 'cart_id' => null])
                ->assertOk(),
        );

        $this->assertTrue($race['paused'], 'Buy Now created the token\'s cart.');
        $this->assertSame(200, $race['actor']['status'] ?? null, 'The add went through: '.$race['actor_output']);
        $cart = $this->soleCartOf($token);
        $this->assertMatchesRegularExpression('/^select pg_advisory_xact_lock\(/', (string) $race['waited_at'], 'The add waits for Buy Now at the token: '.$race['actor_output']);
        $this->assertSame([$this->shirt->id => 3, $this->mug->id => 1], $this->contents($cart), 'Both writes landed in the one cart.');
        $this->withHeader('X-Cart-Token', $token)->getJson('/api/v1/cart')
            ->assertOk()
            ->assertJsonPath('data.id', $cart->id)
            ->assertJsonCount(2, 'data.lines');
    }

    public function test_a_guest_buy_now_waits_for_the_cart_an_add_is_creating(): void
    {
        $this->catalog();
        $token = (string) Str::uuid();
        $buyNow = $this->actor(['guest-buy-now', (string) $this->mug->id, $token]);

        $race = $this->pausedAt(
            static fn (QueryExecuted $query): bool => str_starts_with($query->sql, 'select * from "sh_carts" where "customer_id" is null'),
            $buyNow,
            fn () => $this->withHeader('X-Cart-Token', $token)
                ->postJson('/api/v1/cart/items', ['product_id' => $this->shirt->id, 'quantity' => 3])
                ->assertOk(),
        );

        $this->assertTrue($race['paused'], 'The add looked the token up.');
        $cart = $this->soleCartOf($token);
        $this->assertMatchesRegularExpression('/^select pg_advisory_xact_lock\(/', (string) $race['waited_at'], 'Buy Now waits for the add at the token: '.$race['actor_output']);
        // Buy Now then meets the add's cart: before the add's line (it buys,
        // and the add's shirts join the cart), or after it (a cart with
        // lines it never showed: 409, the shirts stay).
        $expected = match ($race['actor']['status'] ?? null) {
            200 => [$this->shirt->id => 3, $this->mug->id => 1],
            409 => [$this->shirt->id => 3],
            default => null,
        };
        $this->assertNotNull($expected, 'Buy Now bought or was refused: '.$race['actor_output']);
        $this->assertSame($expected, $this->contents($cart));
    }

    /**
     * Runs $write in the test's session and, once it ran the statement
     * $pauseHere accepts, starts $actor and holds the write there until the
     * actor's session waits on a lock the write holds (or the actor ends).
     *
     * @param  \Closure(QueryExecuted): bool  $pauseHere
     * @return array{paused: bool, waited_at: string|null, actor: array<string, mixed>, actor_output: string}
     */
    private function pausedAt(\Closure $pauseHere, Process $actor, \Closure $write): array
    {
        $this->assertSame(0, DB::transactionLevel(), 'Nothing wraps the write: the other session must see committed rows.');

        $writer = $this->backendPid();
        $connection = DB::getDefaultConnection();
        $paused = false;
        $waitedAt = null;

        DB::listen(function (QueryExecuted $query) use ($actor, $pauseHere, $writer, $connection, &$paused, &$waitedAt): void {
            if ($paused || $query->connectionName !== $connection || ! $pauseHere($query)) {
                return;
            }

            $paused = true;
            $actor->start();
            $waitedAt = $this->lockWaitOf($actor, $writer);
        });

        $write();
        $actor->wait();

        return [
            'paused' => $paused,
            'waited_at' => $waitedAt,
            'actor' => $this->lastJsonLine($actor->getOutput()),
            'actor_output' => $actor->getOutput().$actor->getErrorOutput(),
        ];
    }

    private function catalog(): void
    {
        $currency = $this->sellInRupiah();
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);

        foreach (['shirt' => 50000, 'mug' => 30000] as $name => $amount) {
            $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
            Price::query()->create(['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'amount' => $amount, 'currency_id' => $currency->id]);
            $product->mutateStock($inventory->id, 10);
            $this->{$name} = $product;
        }
    }

    private function soleCartOf(string $token): Cart
    {
        $carts = Cart::query()->whereNull('customer_id')->whereNull('completed_at')->get()
            ->filter(static fn (Cart $cart): bool => data_get($cart->metadata, 'guest_token') === $token);

        $this->assertCount(1, $carts, 'The token has one open cart.');

        return $carts->sole();
    }

    /**
     * @return array<int, int> product id => quantity
     */
    private function contents(Cart $cart): array
    {
        $contents = $cart->lines()->pluck('quantity', 'purchasable_id')->map(static fn (mixed $quantity): int => (int) $quantity)->all();
        ksort($contents);

        return $contents;
    }
}
