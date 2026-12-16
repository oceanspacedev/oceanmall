<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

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
 * A signed-in customer has one open cart on the web and in the app. A
 * browser session that holds no cart (signed in before the app adopted a
 * guest cart, or after its cart was ordered) takes the customer's open cart
 * (CustomerCart::current(), under the customer lock, created only when there
 * is none) and keeps it in the session.
 *
 * Before, cartSession() created a second cart for the customer: the app
 * then showed the newer cart, the guest items it adopted vanished from it,
 * and web place order shipped the web cart while the app cart stayed open.
 */
final class WebAndAppShareOneCartTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::factory()->create(['cca2' => 'ID']);
        Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id])->countries()->attach($country->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);
        Cache::flush();

        $this->product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->product->mutateStock($inventory->id, 10);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $currency->id]);
    }

    public function test_a_web_add_after_the_app_adopted_a_guest_cart_goes_into_that_cart(): void
    {
        $buyer = User::factory()->create();
        $token = (string) Str::uuid();

        // A guest cart of two, adopted by the app's login.
        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 2])
            ->assertOk();
        Sanctum::actingAs($buyer);
        $adopted = $this->withHeader('X-Cart-Token', $token)->getJson('/api/v1/cart')->assertOk()->json('data.id');
        $this->flushHeaders();

        // A browser already signed in, its session holding no cart, adds three.
        $this->actingAs($buyer)->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $this->product->id, 'quantity' => 3])->assertSessionHasNoErrors();

        $this->assertSame([$adopted], Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->pluck('id')->all(), 'The customer has one open cart.');
        $this->getJson('/api/v1/cart')
            ->assertOk()
            ->assertJsonPath('data.id', $adopted)
            ->assertJsonPath('data.lines.0.quantity', 5)
            ->assertJsonCount(1, 'data.lines');
    }

    public function test_a_signed_in_browser_without_a_session_cart_shows_the_app_cart(): void
    {
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertOk();
        $appCart = Cart::query()->where('customer_id', $buyer->id)->sole();

        $this->actingAs($buyer)->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $this->product->id, 'quantity' => 1])->assertSessionHasNoErrors();

        $this->assertSame([$appCart->id], Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->pluck('id')->all(), 'The customer has one open cart.');
        $this->assertSame(2, (int) $appCart->lines()->sole()->quantity, 'The web add went into the app cart.');
    }
}
