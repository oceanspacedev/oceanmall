<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * The app's "Beli sekarang" replaces the cart the screen showed with one
 * product in ONE locked transaction (POST /api/v1/cart/buy-now): the product,
 * its price in the cart's currency and its stock are checked before
 * anything is removed, so a refused buy leaves the cart as it was. The
 * request names the cart the screen showed (`cart_id`, null when it showed
 * none): another cart, or a cart with lines when the screen showed none, is
 * refused (409) and left as it is.
 *
 * Before, the app emptied the cart (DELETE /cart) and then added the
 * product: an add refused for its stock or price left an empty cart, and a
 * screen that had shown no cart since the last order emptied the cart the
 * website had filled meanwhile.
 */
final class AppBuyNowTest extends TestCase
{
    use RefreshDatabase;

    private Product $shirt;

    private Product $mug;

    private Zone $zone;

    private Inventory $inventory;

    private Currency $rupiah;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $this->rupiah = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::factory()->create(['cca2' => 'ID']);
        $this->zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $this->rupiah->id]);
        $this->zone->countries()->attach($country->id);
        $this->inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $this->rupiah->id]);
        Cache::flush();

        $this->shirt = $this->product(stock: 20, price: 50000);
        $this->mug = $this->product(stock: 2, price: 30000);
    }

    public function test_buy_now_replaces_the_shown_cart_with_the_product(): void
    {
        $cart = $this->signedInCartWith([[$this->shirt, 2]]);

        $this->postJson('/api/v1/cart/buy-now', ['product_id' => $this->mug->id, 'quantity' => 2, 'cart_id' => $cart->id])
            ->assertOk()
            ->assertJsonPath('data.id', $cart->id)
            ->assertJsonCount(1, 'data.lines')
            ->assertJsonPath('data.lines.0.quantity', 2);

        $this->assertSame([$this->mug->id => 2], $this->contents($cart));
    }

    public function test_a_buy_refused_for_its_stock_keeps_the_cart(): void
    {
        $cart = $this->signedInCartWith([[$this->shirt, 3]]);

        $this->postJson('/api/v1/cart/buy-now', ['product_id' => $this->mug->id, 'quantity' => 5, 'cart_id' => $cart->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Stok tidak mencukupi.');

        $this->assertSame([$this->shirt->id => 3], $this->contents($cart), 'The three units stay in the cart.');
    }

    public function test_a_buy_refused_for_want_of_a_price_in_the_cart_currency_keeps_the_cart(): void
    {
        $cart = $this->signedInCartWith([[$this->shirt, 3]]);
        $dollar = Currency::query()->where('code', 'USD')->first()
            ?? Currency::factory()->create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'format' => '$1,234.56']);
        $dollarOnly = $this->product(stock: 5, price: 699, currency: $dollar);

        $this->postJson('/api/v1/cart/buy-now', ['product_id' => $dollarOnly->id, 'quantity' => 1, 'cart_id' => $cart->id])
            ->assertStatus(422);

        $this->assertSame([$this->shirt->id => 3], $this->contents($cart));
    }

    public function test_a_screen_that_showed_no_cart_does_not_empty_a_cart_filled_meanwhile(): void
    {
        $cart = $this->signedInCartWith([[$this->shirt, 3]]);

        $this->postJson('/api/v1/cart/buy-now', ['product_id' => $this->mug->id, 'quantity' => 1, 'cart_id' => null])
            ->assertStatus(409);

        $this->assertSame([$this->shirt->id => 3], $this->contents($cart), 'The cart the website filled stays.');
    }

    public function test_a_screen_that_showed_no_cart_buys_into_a_new_cart(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $id = $this->postJson('/api/v1/cart/buy-now', ['product_id' => $this->mug->id, 'quantity' => 1, 'cart_id' => null])
            ->assertOk()
            ->json('data.id');

        $this->assertSame([$this->mug->id => 1], $this->contents(Cart::query()->findOrFail($id)));
    }

    public function test_a_screen_of_an_ordered_cart_does_not_empty_the_next_cart(): void
    {
        $shown = $this->signedInCartWith([[$this->shirt, 1]]);
        $shown->forceFill(['completed_at' => now()])->save();
        $next = Cart::query()->create(['currency_code' => 'IDR', 'zone_id' => $this->zone->id, 'customer_id' => $shown->customer_id]);
        $next->lines()->create(['purchasable_type' => $this->shirt->getMorphClass(), 'purchasable_id' => $this->shirt->id, 'quantity' => 3, 'unit_price_amount' => 50000]);

        $this->postJson('/api/v1/cart/buy-now', ['product_id' => $this->mug->id, 'quantity' => 1, 'cart_id' => $shown->id])
            ->assertStatus(409);

        $this->assertSame([$this->shirt->id => 3], $this->contents($next));
    }

    public function test_buy_now_names_the_cart_it_replaces(): void
    {
        $cart = $this->signedInCartWith([[$this->shirt, 3]]);

        $this->postJson('/api/v1/cart/buy-now', ['product_id' => $this->mug->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonValidationErrors('cart_id');

        $this->assertSame([$this->shirt->id => 3], $this->contents($cart));
    }

    public function test_a_guest_buys_now_into_the_guest_cart(): void
    {
        $token = (string) Str::uuid();
        $id = $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/cart/items', ['product_id' => $this->shirt->id, 'quantity' => 2])
            ->assertOk()
            ->json('data.id');

        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/cart/buy-now', ['product_id' => $this->mug->id, 'quantity' => 1, 'cart_id' => $id])
            ->assertOk()
            ->assertJsonPath('data.id', $id);

        $this->assertSame([$this->mug->id => 1], $this->contents(Cart::query()->findOrFail($id)));
    }

    /**
     * The app showed the account's cart empty (it has an id); the website
     * then put three shirts in it. Before, Buy Now with that id replaced
     * them: only the identity was compared. The screen sends the cart's
     * content revision it showed (`cart_revision`).
     */
    public function test_lines_added_since_the_screen_showed_the_cart_empty_are_kept(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $shown = $this->getJson('/api/v1/cart')->assertOk()->assertJsonCount(0, 'data.lines')->json('data');
        $this->assertNotNull($shown['id']);
        $this->assertIsString($shown['revision'] ?? null);
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->shirt->id, 'quantity' => 3])->assertOk();

        $this->postJson('/api/v1/cart/buy-now', ['product_id' => $this->mug->id, 'quantity' => 1, 'cart_id' => $shown['id'], 'cart_revision' => $shown['revision']])
            ->assertStatus(409);

        $this->assertSame([$this->shirt->id => 3], $this->contents(Cart::query()->findOrFail($shown['id'])));
    }

    public function test_a_cart_changed_since_the_screen_showed_it_is_kept_until_it_is_shown_again(): void
    {
        $cart = $this->signedInCartWith([[$this->shirt, 1]]);
        $shown = $this->getJson('/api/v1/cart')->assertOk()->json('data');
        // Another device adds two more.
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->shirt->id, 'quantity' => 2])->assertOk();

        $this->postJson('/api/v1/cart/buy-now', ['product_id' => $this->mug->id, 'quantity' => 1, 'cart_id' => $cart->id, 'cart_revision' => $shown['revision']])
            ->assertStatus(409);
        $this->assertSame([$this->shirt->id => 3], $this->contents($cart));

        $again = $this->getJson('/api/v1/cart')->assertOk()->json('data');
        $this->assertNotSame($shown['revision'], $again['revision']);
        $this->postJson('/api/v1/cart/buy-now', ['product_id' => $this->mug->id, 'quantity' => 1, 'cart_id' => $cart->id, 'cart_revision' => $again['revision']])
            ->assertOk();
        $this->assertSame([$this->mug->id => 1], $this->contents($cart));
    }

    /**
     * Another device turned the one shirt into three while GET /cart was
     * answering: after the answer had read its lines, before it named
     * their revision. Before, the revision was read from the cart again,
     * so it covered three shirts while the screen showed one, and Buy Now
     * with that exact answer replaced all three.
     */
    public function test_the_revision_names_the_lines_the_answer_shows(): void
    {
        $cart = $this->signedInCartWith([[$this->shirt, 1]]);
        $line = $cart->lines()->sole();
        $staged = false;

        // The answer's last read before it names the revision: the photos of
        // the lines it serializes.
        DB::listen(function (QueryExecuted $query) use ($line, &$staged): void {
            if ($staged || ! str_starts_with($query->sql, 'select * from "media"')) {
                return;
            }

            $staged = true;
            CartLine::query()->whereKey($line->id)->update(['quantity' => 3]);
        });

        $shown = $this->getJson('/api/v1/cart')->assertOk()->json('data');

        $this->assertTrue($staged, 'The other device changed the cart while it was read.');
        $this->assertSame(1, $shown['lines'][0]['quantity'] ?? null, 'The answer shows the one shirt it read.');
        $this->postJson('/api/v1/cart/buy-now', ['product_id' => $this->mug->id, 'quantity' => 1, 'cart_id' => $cart->id, 'cart_revision' => $shown['revision']])
            ->assertStatus(409);
        $this->assertSame([$this->shirt->id => 3], $this->contents($cart), 'The three shirts the screen never showed stay.');
    }

    /**
     * After a refused Buy Now the app reads the cart again to show what it
     * holds. Before, that read was the ordinary GET /cart, which merges the
     * device's guest cart into the account's (or creates an account cart):
     * the refusal changed nothing, the read right after it did.
     */
    public function test_a_read_only_cart_read_neither_merges_nor_creates_a_cart(): void
    {
        $token = (string) Str::uuid();
        $guest = $this->guestCartWith($token, [[$this->shirt, 3]]);
        $buyer = User::factory()->create();
        $account = $this->accountCartWith($buyer, [[$this->shirt, 1]]);
        Sanctum::actingAs($buyer);

        $this->withHeader('X-Cart-Token', $token)->getJson('/api/v1/cart?read_only=1')
            ->assertOk()
            ->assertJsonPath('data.id', $account->id)
            ->assertJsonPath('data.lines.0.quantity', 1);

        $this->assertSame([$this->shirt->id => 3], $this->contents($guest), 'The guest cart is not merged.');
        $this->assertSame([$this->shirt->id => 1], $this->contents($account));

        Sanctum::actingAs($other = User::factory()->create());
        $this->withHeader('X-Cart-Token', $token)->getJson('/api/v1/cart?read_only=1')
            ->assertOk()
            ->assertJsonPath('data.id', null);
        $this->assertSame(0, Cart::query()->where('customer_id', $other->id)->count(), 'No account cart is created.');
        $this->assertSame([$this->shirt->id => 3], $this->contents($guest), 'Nor is the guest cart adopted.');

        $this->app['auth']->forgetGuards();
        $this->withHeader('X-Cart-Token', (string) Str::uuid())->getJson('/api/v1/cart?read_only=1')
            ->assertOk()
            ->assertJsonPath('data.id', null);
        $this->assertSame(2, Cart::query()->count(), 'No guest cart is created either.');
    }

    public function test_an_app_build_that_sends_no_revision_buys_as_before(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $id = $this->getJson('/api/v1/cart')->assertOk()->json('data.id');
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->shirt->id, 'quantity' => 3])->assertOk();

        $this->postJson('/api/v1/cart/buy-now', ['product_id' => $this->mug->id, 'quantity' => 1, 'cart_id' => $id])->assertOk();

        $this->assertSame([$this->mug->id => 1], $this->contents(Cart::query()->findOrFail($id)));
    }

    /**
     * The device still holds a guest cart (X-Cart-Token) beside the
     * account's: the next cart read merges it in. Before, Buy Now left it,
     * and GET /cart then turned the one shirt bought into four.
     */
    public function test_buy_now_absorbs_the_guest_cart_so_the_next_cart_read_keeps_the_quantity(): void
    {
        $token = (string) Str::uuid();
        $guest = $this->guestCartWith($token, [[$this->shirt, 3]]);
        $buyer = User::factory()->create();
        $account = $this->accountCartWith($buyer, [[$this->shirt, 1]]);
        Sanctum::actingAs($buyer);

        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/cart/buy-now', ['product_id' => $this->shirt->id, 'quantity' => 1, 'cart_id' => $account->id])
            ->assertOk()
            ->assertJsonPath('data.id', $account->id)
            ->assertJsonPath('data.lines.0.quantity', 1);

        $this->assertNull(Cart::query()->find($guest->id), 'The guest cart went with the account cart\'s other lines.');
        $this->withHeader('X-Cart-Token', $token)->getJson('/api/v1/cart')
            ->assertOk()
            ->assertJsonPath('data.id', $account->id)
            ->assertJsonCount(1, 'data.lines')
            ->assertJsonPath('data.lines.0.quantity', 1);
        $this->assertSame([$this->shirt->id => 1], $this->contents($account));
    }

    public function test_buy_now_without_an_account_cart_absorbs_the_guest_cart(): void
    {
        $token = (string) Str::uuid();
        $guest = $this->guestCartWith($token, [[$this->shirt, 3]]);
        Sanctum::actingAs($buyer = User::factory()->create());

        $id = $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/cart/buy-now', ['product_id' => $this->mug->id, 'quantity' => 1, 'cart_id' => null])
            ->assertOk()
            ->json('data.id');

        $this->assertNull(Cart::query()->find($guest->id));
        $this->withHeader('X-Cart-Token', $token)->getJson('/api/v1/cart')->assertOk()->assertJsonPath('data.id', $id)->assertJsonCount(1, 'data.lines');
        $this->assertSame([$id], Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->pluck('id')->all());
        $this->assertSame([$this->mug->id => 1], $this->contents(Cart::query()->findOrFail($id)));
    }

    public function test_a_refused_buy_keeps_the_guest_cart_too(): void
    {
        $token = (string) Str::uuid();
        $guest = $this->guestCartWith($token, [[$this->shirt, 3]]);
        $buyer = User::factory()->create();
        $account = $this->accountCartWith($buyer, [[$this->shirt, 1]]);
        Sanctum::actingAs($buyer);

        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/cart/buy-now', ['product_id' => $this->mug->id, 'quantity' => 5, 'cart_id' => $account->id])
            ->assertStatus(422);

        $this->assertSame([$this->shirt->id => 3], $this->contents($guest));
        $this->assertSame([$this->shirt->id => 1], $this->contents($account));
    }

    /**
     * Before, the cart was created before the price and stock were
     * checked: a refused first buy left an empty cart behind.
     */
    public function test_a_refused_first_buy_leaves_no_cart(): void
    {
        $dollar = Currency::query()->where('code', 'USD')->first()
            ?? Currency::factory()->create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'format' => '$1,234.56']);
        $dollarOnly = $this->product(stock: 5, price: 699, currency: $dollar);
        Sanctum::actingAs($buyer = User::factory()->create());

        $this->postJson('/api/v1/cart/buy-now', ['product_id' => $dollarOnly->id, 'quantity' => 1, 'cart_id' => null])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Harga produk belum tersedia.');
        $this->postJson('/api/v1/cart/buy-now', ['product_id' => $this->mug->id, 'quantity' => 5, 'cart_id' => null])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Stok tidak mencukupi.');
        $this->assertSame(0, Cart::query()->where('customer_id', $buyer->id)->count(), 'No empty account cart.');

        $token = (string) Str::uuid();
        $this->app['auth']->forgetGuards();
        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/cart/buy-now', ['product_id' => $dollarOnly->id, 'quantity' => 1, 'cart_id' => null])
            ->assertStatus(422);
        $this->assertSame(0, Cart::query()->whereNull('customer_id')->count(), 'No empty guest cart.');
    }

    /**
     * @param  list<array{0: Product, 1: int}>  $lines
     */
    private function guestCartWith(string $token, array $lines): Cart
    {
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'zone_id' => $this->zone->id, 'metadata' => ['guest_token' => $token]]);
        $this->fill($cart, $lines);

        return $cart;
    }

    /**
     * @param  list<array{0: Product, 1: int}>  $lines
     */
    private function accountCartWith(User $buyer, array $lines): Cart
    {
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'zone_id' => $this->zone->id, 'customer_id' => $buyer->id]);
        $this->fill($cart, $lines);

        return $cart;
    }

    /**
     * @param  list<array{0: Product, 1: int}>  $lines
     */
    private function fill(Cart $cart, array $lines): void
    {
        foreach ($lines as [$product, $quantity]) {
            $cart->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'quantity' => $quantity, 'unit_price_amount' => (int) $product->getPrice('IDR')?->amount]);
        }
    }

    /**
     * @param  list<array{0: Product, 1: int}>  $lines
     */
    private function signedInCartWith(array $lines): Cart
    {
        Sanctum::actingAs(User::factory()->create());
        $id = null;

        foreach ($lines as [$product, $quantity]) {
            $id = $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => $quantity])->assertOk()->json('data.id');
        }

        return Cart::query()->findOrFail($id);
    }

    private function product(int $stock, int $price, ?Currency $currency = null): Product
    {
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $product->mutateStock($this->inventory->id, $stock);
        Price::query()->create(['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'amount' => $price, 'currency_id' => ($currency ?? $this->rupiah)->id]);

        return $product;
    }

    /**
     * @return array<int, int> product id => quantity
     */
    private function contents(Cart $cart): array
    {
        return $cart->lines()->pluck('quantity', 'purchasable_id')->map(static fn (mixed $quantity): int => (int) $quantity)->all();
    }
}
