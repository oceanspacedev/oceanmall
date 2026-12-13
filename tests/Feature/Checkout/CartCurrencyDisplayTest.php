<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * A web session that holds a cart shows the cart's zone and currency, on
 * every page; the zone the session selected is only for browsing without a
 * cart. A page view never reprices the cart. The cart and checkout pages
 * format the cart's money with the cart's currency_code.
 *
 * Before, a signed-in browser with United States selected was bound to the
 * IDR cart the app filled and kept publishing USD: the cart and checkout
 * pages formatted the Rp50.000 line with USD (format.ts divides by 100:
 * US$500), and selecting United States again changed nothing.
 */
final class CartCurrencyDisplayTest extends TestCase
{
    use RefreshDatabase;

    private Zone $indonesia;

    private Zone $america;

    private Product $usdOnly;

    private Product $idrOnly;

    private Inventory $inventory;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $manifest = public_path('build/manifest.json');
        $this->withHeader('X-Inertia-Version', file_exists($manifest) ? hash_file('xxh128', $manifest) : '');

        $idr = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $usd = Currency::query()->where('code', 'USD')->first()
            ?? Currency::factory()->create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'format' => '$1,234.56']);
        $this->indonesia = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $idr->id]);
        $this->indonesia->countries()->attach(Country::factory()->create(['cca2' => 'ID'])->id);
        $this->america = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $usd->id]);
        $this->america->countries()->attach(Country::factory()->create(['cca2' => 'US'])->id);
        $this->inventory = Inventory::factory()->create(['is_default' => true]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $idr->id]);
        Cache::flush();

        $this->usdOnly = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $this->usdOnly->mutateStock($this->inventory->id, 10);
        Price::query()->create(['priceable_type' => $this->usdOnly->getMorphClass(), 'priceable_id' => $this->usdOnly->id, 'amount' => 699, 'currency_id' => $usd->id]);

        $this->idrOnly = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $this->idrOnly->mutateStock($this->inventory->id, 10);
        Price::query()->create(['priceable_type' => $this->idrOnly->getMorphClass(), 'priceable_id' => $this->idrOnly->id, 'amount' => 50000, 'currency_id' => $idr->id]);
    }

    public function test_the_cart_and_checkout_show_the_app_cart_in_its_own_currency(): void
    {
        [$buyer, $cart] = $this->buyerWithAppCartInRupiah();
        $this->actingAs($buyer)->withSession(['zone_country_code' => 'US']);

        foreach (['shop.cart', 'shop.checkout.index', 'home'] as $route) {
            $this->get(route($route))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('shop.currency', 'IDR')
                    ->where('shop.zone.country_code', 'ID')
                    ->where('shop.zone.currency_code', 'IDR')
                    ->where('shop.cart_count', 1));
        }

        // What the cart and checkout pages format: the cart's amounts with
        // the cart's currency_code (cart.vue / checkout.vue).
        foreach (['shop.cart', 'shop.checkout.index'] as $route) {
            $this->get(route($route))
                ->assertInertia(fn (Assert $page) => $page
                    ->where('cart.id', $cart->id)
                    ->where('cart.currency_code', 'IDR')
                    ->where('cartContext.total', 50000));
        }

        $cart->refresh();
        $this->assertSame(['IDR', $this->indonesia->id, 50000], [$cart->currency_code, (int) $cart->zone_id, (int) $cart->lines()->sole()->unit_price_amount], 'A page view does not reprice the cart.');
        $this->assertSame('ID', session('zone_country_code'), 'The session shows the cart\'s zone.');
    }

    public function test_browsing_without_a_cart_keeps_the_selected_zone(): void
    {
        $this->actingAs(User::factory()->create())->withSession(['zone_country_code' => 'US']);

        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('shop.currency', 'USD')
                ->where('shop.zone.country_code', 'US')
                ->where('shop.cart_count', 0));
        $this->assertSame(0, Cart::query()->count());
    }

    public function test_switching_to_another_country_moves_the_cart_there(): void
    {
        [$buyer, $cart] = $this->buyerWithAppCartInRupiah();
        $this->actingAs($buyer)->withSession(['zone_country_code' => 'US']);
        $this->get(route('shop.cart'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('shop.zone.country_code', 'ID'));

        $this->patch(route('shop.zone.update'), ['cart_id' => $this->shownCartId(), 'country_code' => 'US'])->assertSessionHasNoErrors();

        $cart->refresh();
        $this->assertSame(['USD', $this->america->id], [$cart->currency_code, (int) $cart->zone_id], 'The explicit switch moves the cart.');
        $this->assertSame(0, $cart->lines()->count(), 'A line with no US price leaves it.');

        $this->post(route('shop.cart.add'), ['product_id' => $this->usdOnly->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->get(route('shop.cart'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('shop.currency', 'USD')
                ->where('cart.currency_code', 'USD')
                ->where('cartContext.total', 699));
    }

    public function test_selecting_the_displayed_country_reconciles_a_cart_held_in_another_zone(): void
    {
        // A cart in a zone the store no longer sells in: the session cannot
        // show its zone and keeps the one it selected.
        $currency = Currency::query()->where('code', 'EUR')->first()
            ?? Currency::factory()->create(['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'format' => '€1.234,56']);
        $closed = Zone::factory()->create(['is_enabled' => false, 'currency_id' => $currency->id]);
        $buyer = User::factory()->create();
        $cart = Cart::query()->create(['currency_code' => 'EUR', 'zone_id' => $closed->id, 'customer_id' => $buyer->id]);
        $cart->lines()->create(['purchasable_type' => $this->usdOnly->getMorphClass(), 'purchasable_id' => $this->usdOnly->id, 'quantity' => 1, 'unit_price_amount' => 650]);
        $this->actingAs($buyer)->withSession(['zone_country_code' => 'US']);

        $this->get(route('shop.cart'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('shop.zone.country_code', 'US')->where('cart.currency_code', 'EUR'));
        $this->assertSame('EUR', $cart->refresh()->currency_code, 'Reading does not reprice it.');

        $this->patch(route('shop.zone.update'), ['cart_id' => $this->shownCartId(), 'country_code' => 'US'])->assertSessionHasNoErrors();

        $cart->refresh();
        $this->assertSame(['USD', $this->america->id, 699], [$cart->currency_code, (int) $cart->zone_id, (int) $cart->lines()->sole()->unit_price_amount], 'Selecting the country shown moves the cart to it, at its prices.');
    }

    /**
     * @return array{0: User, 1: Cart}
     */
    private function buyerWithAppCartInRupiah(): array
    {
        $buyer = User::factory()->create();
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'zone_id' => $this->indonesia->id, 'customer_id' => $buyer->id]);
        $cart->lines()->create(['purchasable_type' => $this->idrOnly->getMorphClass(), 'purchasable_id' => $this->idrOnly->id, 'quantity' => 1, 'unit_price_amount' => 50000]);

        return [$buyer, $cart];
    }
}
