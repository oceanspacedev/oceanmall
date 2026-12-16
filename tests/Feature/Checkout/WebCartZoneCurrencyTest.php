<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * A customer's first cart made on the web is made in the zone and currency
 * the web session selected; a cart that already exists keeps its own, as
 * the app made it, until the buyer switches zone. A refused add leaves no
 * empty cart behind.
 *
 * Before, the web's first customer cart took the store default (ID, IDR)
 * whatever the session selected: with US/USD selected, adding a product
 * priced only in USD was refused and left an empty IDR cart, which every
 * later add then used.
 */
final class WebCartZoneCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private Zone $indonesia;

    private Zone $america;

    private Product $usdOnly;

    private Product $idrOnly;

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
        $inventory = Inventory::factory()->create(['is_default' => true]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $idr->id]);
        Cache::flush();

        $this->usdOnly = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $this->usdOnly->mutateStock($inventory->id, 10);
        Price::query()->create(['priceable_type' => $this->usdOnly->getMorphClass(), 'priceable_id' => $this->usdOnly->id, 'amount' => 699, 'currency_id' => $usd->id]);

        $this->idrOnly = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $this->idrOnly->mutateStock($inventory->id, 10);
        Price::query()->create(['priceable_type' => $this->idrOnly->getMorphClass(), 'priceable_id' => $this->idrOnly->id, 'amount' => 50000, 'currency_id' => $idr->id]);
    }

    public function test_the_first_web_cart_of_a_customer_takes_the_selected_zone_and_currency(): void
    {
        $buyer = User::factory()->create();
        $this->actingAs($buyer)->withSession(['zone_country_code' => 'US']);

        $this->post(route('shop.cart.add'), ['product_id' => $this->usdOnly->id, 'quantity' => 1])->assertSessionHasNoErrors();

        $cart = Cart::query()->where('customer_id', $buyer->id)->sole();
        $this->assertSame('USD', $cart->currency_code);
        $this->assertSame($this->america->id, (int) $cart->zone_id);
        $this->assertSame(699, (int) $cart->lines()->sole()->unit_price_amount);
    }

    public function test_a_refused_first_add_leaves_no_cart(): void
    {
        $buyer = User::factory()->create();
        $this->actingAs($buyer)->withSession(['zone_country_code' => 'US']);

        $this->post(route('shop.cart.add'), ['product_id' => $this->idrOnly->id, 'quantity' => 1])->assertSessionHasErrors('cart');

        $this->assertSame(0, Cart::query()->count(), 'No empty cart is left behind.');
    }

    public function test_an_existing_customer_cart_keeps_its_zone_and_currency(): void
    {
        $buyer = User::factory()->create();
        $shared = Cart::query()->create(['currency_code' => 'IDR', 'zone_id' => $this->indonesia->id, 'customer_id' => $buyer->id]);
        $shared->lines()->create(['purchasable_type' => $this->idrOnly->getMorphClass(), 'purchasable_id' => $this->idrOnly->id, 'quantity' => 1, 'unit_price_amount' => 50000]);
        $this->actingAs($buyer)->withSession(['zone_country_code' => 'US']);

        $this->get(route('shop.cart'))->assertOk();
        $this->post(route('shop.cart.add'), ['product_id' => $this->usdOnly->id, 'quantity' => 1])->assertSessionHasErrors('cart');

        $shared->refresh();
        $this->assertSame(['IDR', $this->indonesia->id, 1], [$shared->currency_code, (int) $shared->zone_id, $shared->lines()->count()], 'The shared cart is left as the app made it.');
        $this->assertSame([$shared->id], Cart::query()->where('customer_id', $buyer->id)->pluck('id')->all(), 'No second cart.');
    }

    public function test_a_session_without_a_zone_takes_the_zone_of_its_cart(): void
    {
        $buyer = User::factory()->create();
        $shared = Cart::query()->create(['currency_code' => 'USD', 'zone_id' => $this->america->id, 'customer_id' => $buyer->id]);
        $shared->lines()->create(['purchasable_type' => $this->usdOnly->getMorphClass(), 'purchasable_id' => $this->usdOnly->id, 'quantity' => 1, 'unit_price_amount' => 699]);
        $this->actingAs($buyer)->withSession([(string) config('shopper.cart.session.key', 'shopper_cart') => $shared->id]);

        $this->get(route('shop.cart'))->assertOk();

        $shared->refresh();
        $this->assertSame(['USD', $this->america->id, 1], [$shared->currency_code, (int) $shared->zone_id, $shared->lines()->count()], 'A page view does not move the cart to the default zone.');
        $this->assertSame('US', session('zone_country_code'));
    }
}
