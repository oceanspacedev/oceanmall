<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use App\Models\User;
use App\Support\CustomerCart;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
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
 *
 *   - An add that looked the token's cart up while a login adopted it waits
 *     for the login at the cart, then finds it the account's: it is refused
 *     (409) and writes nothing into the account's cart. Before, the add held
 *     the token only while it looked the cart up, and then wrote the guest's
 *     line into the account's cart (round-24 review, finding 3).
 *   - GET /cart?read_only=1 answers from one snapshot (CartOwner::snapshot(),
 *     REPEATABLE READ): an add committed after its lookup neither waits for
 *     it nor shows in the answer. Before, the lookup and the lines were read
 *     by separate statements, so the answer mixed the two moments (round-24
 *     review, finding 2).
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

    public function test_an_add_waits_for_the_login_adopting_the_token_cart_and_writes_nothing_into_the_account(): void
    {
        $this->catalog();
        $token = (string) Str::uuid();
        $guest = Cart::query()->create(['currency_code' => 'IDR', 'metadata' => ['guest_token' => $token]]);
        $guest->lines()->create(['purchasable_type' => $this->shirt->getMorphClass(), 'purchasable_id' => $this->shirt->id, 'quantity' => 1, 'unit_price_amount' => 50000]);
        $buyer = User::factory()->create();
        $add = $this->actor(['guest-add', (string) $this->mug->id, $token, '3']);

        $race = $this->pausedAt(
            static fn (QueryExecuted $query): bool => DB::transactionLevel() > 0 && str_starts_with($query->sql, 'update "sh_carts" set "customer_id"'),
            $add,
            static fn (): Cart => resolve(CustomerCart::class)->current($buyer, $token),
        );

        $this->assertTrue($race['paused'], 'The login adopted the guest cart.');
        $this->assertMatchesRegularExpression('/^select "id" from "sh_carts" where "sh_carts"\."id" = .+ for update$/', (string) $race['waited_at'], 'The add waits for the login at the cart: '.$race['actor_output']);
        $this->assertSame(409, $race['actor']['status'] ?? null, 'The add is refused once the cart is the account\'s: '.$race['actor_output']);
        $this->assertSame((int) $buyer->id, (int) $guest->fresh()->customer_id);
        $this->assertSame([$this->shirt->id => 1], $this->contents($guest), 'Nothing the guest request sent is in the account\'s cart.');
    }

    public function test_a_read_only_read_answers_from_one_snapshot_and_waits_for_no_add(): void
    {
        $this->catalog();
        $token = (string) Str::uuid();
        $guest = Cart::query()->create(['currency_code' => 'IDR', 'metadata' => ['guest_token' => $token]]);
        $guest->lines()->create(['purchasable_type' => $this->shirt->getMorphClass(), 'purchasable_id' => $this->shirt->id, 'quantity' => 1, 'unit_price_amount' => 50000]);
        $add = $this->actor(['guest-add', (string) $this->mug->id, $token, '3']);
        $response = null;

        $race = $this->pausedAt(
            static fn (QueryExecuted $query): bool => str_starts_with($query->sql, 'select * from "sh_carts" where "customer_id" is null') && str_contains($query->sql, 'guest_token'),
            $add,
            function () use ($token, &$response): void {
                $response = $this->withHeader('X-Cart-Token', $token)->getJson('/api/v1/cart?read_only=1');
            },
        );

        $this->assertTrue($race['paused'], 'The read looked the token\'s cart up.');
        $this->assertNull($race['waited_at'], 'The add waits for no lock of the read: '.$race['actor_output']);
        $this->assertSame(200, $race['actor']['status'] ?? null, 'The add went through: '.$race['actor_output']);
        $response->assertOk()->assertJsonPath('data.id', $guest->id)->assertJsonCount(1, 'data.lines');
        $this->assertSame(1, (int) collect($response->json('data.lines'))->sum('quantity'), 'The answer shows the cart as of its lookup, without the mug added after it.');
        $this->assertSame([$this->shirt->id => 1, $this->mug->id => 3], $this->contents($guest), 'The add is stored.');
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
