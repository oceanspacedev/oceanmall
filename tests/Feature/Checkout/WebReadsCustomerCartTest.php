<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * A signed-in browser reads the customer's one open cart, whoever filled
 * it: the web session is bound to that cart before any page, badge or cart
 * action reads it (BindCustomerWebCart), and a read never creates one.
 *
 * Before, every web read took only the cart id the session held: once the
 * buyer was signed in on the web, units the app added later stayed out of
 * the cart page (cart null), the header badge (0) and checkout (redirected
 * to the cart), while the customer's cart held them. Only a web add bound it.
 */
final class WebReadsCustomerCartTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $manifest = public_path('build/manifest.json');
        $this->withHeader('X-Inertia-Version', file_exists($manifest) ? hash_file('xxh128', $manifest) : '');

        $currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $zone->paymentMethods()->attach(PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true])->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);
        Cache::flush();

        $this->product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->product->mutateStock($inventory->id, 10);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $currency->id]);

        Discount::query()->create([
            'code' => 'LAMA10', 'is_active' => true, 'type' => DiscountType::Percentage, 'value' => 10,
            'apply_to' => DiscountApplyTo::Order->value, 'min_required' => DiscountRequirement::None->value,
            'eligibility' => DiscountEligibility::Everyone->value, 'usage_limit' => null, 'total_use' => 0,
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(),
        ]);
    }

    public function test_every_web_read_shows_the_cart_the_app_filled_after_sign_in(): void
    {
        $buyer = User::factory()->create();

        // Signed in on the web first: nothing to show, and nothing created.
        $this->actingAs($buyer)->withSession(['zone_country_code' => 'ID']);
        $this->get(route('shop.cart'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('cart', null)->where('shop.cart_count', 0));
        $this->get(route('shop.checkout.index'))->assertRedirect(route('shop.cart'));
        $this->assertSame(0, Cart::query()->count(), 'Reading the web cart creates none.');

        // Then the app adds two.
        Sanctum::actingAs($buyer);
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 2])->assertOk();
        $appCart = Cart::query()->where('customer_id', $buyer->id)->sole();

        $this->actingAs($buyer);
        $this->get(route('shop.cart'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('cart.id', $appCart->id)
                ->where('cart.lines.0.quantity', 2)
                ->where('shop.cart_count', 2));
        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('shop.cart_count', 2));
        $this->get(route('shop.checkout.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('shop/checkout'));

        $this->post(route('shop.cart.coupon.store'), ['cart_id' => $this->shownCartId(), 'code' => 'LAMA10'])->assertSessionHasNoErrors();
        $this->assertSame('LAMA10', $appCart->refresh()->coupon_code, 'The coupon went on the app cart.');

        $line = $appCart->lines()->sole();
        $this->patch(route('shop.cart.update', $line->id), ['quantity' => 3])->assertSessionHasNoErrors();
        $this->assertSame(3, (int) $line->refresh()->quantity, 'The web update changed the app cart.');

        $this->delete(route('shop.cart.coupon.destroy'), ['cart_id' => $this->shownCartId()])->assertSessionHasNoErrors();
        $this->assertNull($appCart->refresh()->coupon_code, 'The coupon came off the app cart.');

        $this->delete(route('shop.cart.clear'), ['cart_id' => $this->shownCartId()])->assertSessionHasNoErrors();
        $this->assertSame(0, $appCart->lines()->count(), 'The web clear emptied the app cart.');
        $this->assertSame([$appCart->id], Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->pluck('id')->all(), 'The customer has one open cart.');
    }

    public function test_a_browser_whose_cart_the_app_ordered_shows_the_next_app_cart(): void
    {
        $buyer = User::factory()->create();
        $ordered = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $buyer->id]);
        $this->actingAs($buyer)->withSession(['zone_country_code' => 'ID', (string) config('shopper.cart.session.key', 'shopper_cart') => $ordered->id]);
        $ordered->forceFill(['completed_at' => now()])->save();

        Sanctum::actingAs($buyer);
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertOk();
        $next = Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->sole();

        $this->actingAs($buyer);
        $this->get(route('shop.cart'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('cart.id', $next->id)->where('shop.cart_count', 1));
        $this->assertSame($next->id, session((string) config('shopper.cart.session.key', 'shopper_cart')), 'The session holds the customer\'s open cart.');
    }

    public function test_a_guest_keeps_the_session_cart_and_reads_create_none(): void
    {
        $this->withSession(['zone_country_code' => 'ID']);
        $this->get(route('shop.cart'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('cart', null));
        $this->get(route('home'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('shop.cart_count', 0));
        $this->assertSame(0, Cart::query()->count(), 'Reading the web cart creates none.');

        $this->post(route('shop.cart.add'), ['product_id' => $this->product->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $guest = Cart::query()->sole();
        $this->assertNull($guest->customer_id);
        $this->get(route('shop.cart'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('cart.id', $guest->id)->where('shop.cart_count', 1));
    }
}
