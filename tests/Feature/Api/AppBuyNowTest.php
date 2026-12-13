<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Models\Cart;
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
