<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\CheckoutSession;
use App\Models\CartCheckout;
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
 * A cart-wide write from a web page (empty the cart, a coupon, the shipping
 * address, a payment prepared) acts only on the cart that page showed: it
 * sends the cart's id and is refused, changing nothing, once the session
 * reads another cart. A line change names its line, and a line of another
 * cart is refused the same way. Reads keep binding the session to the
 * customer's open cart.
 *
 * Before, a tab still showing cart A (ordered meanwhile through the app)
 * emptied cart B, which the app filled after: the session was bound to B
 * before the write ran, and "Kosongkan keranjang" cleared a cart the buyer
 * never saw.
 */
final class StaleCartPageWriteTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private PaymentMethod $payment;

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
        $this->payment = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->paymentMethods()->attach($this->payment->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);
        Cache::flush();

        $this->product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->product->mutateStock($inventory->id, 20);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $currency->id]);

        Discount::query()->create([
            'code' => 'LAMA10', 'is_active' => true, 'type' => DiscountType::Percentage, 'value' => 10,
            'apply_to' => DiscountApplyTo::Order->value, 'min_required' => DiscountRequirement::None->value,
            'eligibility' => DiscountEligibility::Everyone->value, 'usage_limit' => null, 'total_use' => 0,
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(),
        ]);
    }

    public function test_emptying_the_cart_from_a_page_of_the_ordered_cart_leaves_the_next_cart(): void
    {
        [$shown, $next] = $this->pageShowingCartTheAppOrdered();

        $this->delete(route('shop.cart.clear'), ['cart_id' => $shown->id])->assertSessionHasErrors('cart');

        $this->assertSame(3, (int) $next->lines()->sum('quantity'), 'The cart the page never showed keeps its lines.');

        // Reloaded, the page shows the next cart, and emptying it works.
        $this->get(route('shop.cart'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('cart.id', $next->id));
        $this->delete(route('shop.cart.clear'), ['cart_id' => $next->id])->assertSessionHasNoErrors();
        $this->assertSame(0, $next->lines()->count());
    }

    public function test_a_coupon_from_a_page_of_the_ordered_cart_changes_nothing(): void
    {
        [$shown, $next] = $this->pageShowingCartTheAppOrdered();

        $this->post(route('shop.cart.coupon.store'), ['code' => 'LAMA10', 'cart_id' => $shown->id])->assertSessionHasErrors('cart');
        $this->assertNull($next->refresh()->coupon_code, 'No coupon went on the cart the page never showed.');

        $next->forceFill(['coupon_code' => 'LAMA10'])->save();
        $this->delete(route('shop.cart.coupon.destroy'), ['cart_id' => $shown->id])->assertSessionHasErrors('cart');
        $this->assertSame('LAMA10', $next->refresh()->coupon_code, 'Nor was one taken off it.');

        $this->delete(route('shop.cart.coupon.destroy'), ['cart_id' => $next->id])->assertSessionHasNoErrors();
        $this->assertNull($next->refresh()->coupon_code);
    }

    public function test_an_address_or_a_payment_from_a_page_of_the_ordered_cart_changes_nothing(): void
    {
        [$shown, $next] = $this->pageShowingCartTheAppOrdered();

        $this->post(route('shop.checkout.shipping-address'), [...$this->address(), 'cart_id' => $shown->id])->assertSessionHasErrors('cart');
        $this->assertNull(CartCheckout::of($next)->shipping_address, 'No address was saved for the cart the page never showed.');

        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->payment->id, 'cart_id' => $shown->id])->assertSessionHasErrors('cart');
        $this->assertNull(session(CheckoutSession::PAYMENT), 'No payment was remembered for it.');

        $this->post(route('shop.checkout.shipping-address'), [...$this->address(), 'cart_id' => $next->id])->assertSessionHasNoErrors();
        $this->assertSame('Budi', CartCheckout::of($next)->shipping_address['first_name'] ?? null);
    }

    public function test_a_line_of_another_cart_is_refused(): void
    {
        [$shown, $next] = $this->pageShowingCartTheAppOrdered();
        $oldLine = $shown->lines()->sole();

        $this->patch(route('shop.cart.update', $oldLine->id), ['quantity' => 2])->assertSessionHasErrors('cart');
        $this->delete(route('shop.cart.destroy', $oldLine->id))->assertSessionHasErrors('cart');

        $this->assertSame(3, (int) $next->lines()->sum('quantity'), 'The next cart is left as the app filled it.');
        $this->assertSame(1, (int) $oldLine->refresh()->quantity, 'The ordered cart is left as ordered.');
    }

    /**
     * The country picked in the header of a page still showing cart A moves
     * no cart: the selector sends the cart the page shows (shop.cart_id) and
     * a mismatch is refused before the session's zone or any cart changes.
     *
     * Before, the switch moved whatever cart the session read now: B went to
     * USD and lost its three rupiah-only units.
     */
    public function test_a_country_switch_from_a_page_of_the_ordered_cart_leaves_the_next_cart(): void
    {
        $this->sellInDollarsToo();
        [$shown, $next] = $this->pageShowingCartTheAppOrdered();

        $this->patch(route('shop.zone.update'), ['country_code' => 'US', 'cart_id' => $shown->id])->assertSessionHasErrors('cart');

        $next->refresh();
        $this->assertSame(['IDR', 3], [$next->currency_code, (int) $next->lines()->sum('quantity')], 'The cart the page never showed keeps its currency and lines.');
        $this->assertSame('ID', session('zone_country_code'), 'The session keeps its zone.');

        // Reloaded, the page names the next cart, and the switch moves it.
        $this->get(route('shop.cart'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('shop.cart_id', $next->id));
        $this->patch(route('shop.zone.update'), ['country_code' => 'US', 'cart_id' => $next->id])->assertSessionHasNoErrors();
        $this->assertSame('USD', $next->refresh()->currency_code);
    }

    public function test_a_country_switch_from_a_page_that_showed_no_cart_leaves_a_cart_made_since(): void
    {
        $this->sellInDollarsToo();
        $buyer = User::factory()->create();
        $this->actingAs($buyer)->withSession(['zone_country_code' => 'ID']);
        $this->get(route('home'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('shop.cart_id', null));

        // The app fills a cart meanwhile.
        Sanctum::actingAs($buyer);
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 3])->assertOk();
        $cart = Cart::query()->sole();
        $this->actingAs($buyer, 'web');

        $this->patch(route('shop.zone.update'), ['country_code' => 'US', 'cart_id' => null])->assertSessionHasErrors('cart');
        $this->assertSame(['IDR', 3], [$cart->refresh()->currency_code, (int) $cart->lines()->sum('quantity')]);

        // Browsing without a cart, the page switches freely.
        $this->actingAs(User::factory()->create())->withSession(['zone_country_code' => 'ID']);
        $this->patch(route('shop.zone.update'), ['country_code' => 'US', 'cart_id' => null])->assertSessionHasNoErrors();
        $this->assertSame('US', session('zone_country_code'));
    }

    /**
     * A page loaded before the cart-id check (an open tab across the deploy)
     * sends no cart_id: its cart-wide write is refused with a reload prompt,
     * never performed on whatever cart the session reads.
     */
    public function test_a_cart_wide_write_without_a_cart_id_is_refused_with_a_reload_prompt(): void
    {
        $this->sellInDollarsToo();
        [, $next] = $this->pageShowingCartTheAppOrdered();
        $next->forceFill(['coupon_code' => 'LAMA10'])->save();
        $reload = __('Halaman ini perlu dimuat ulang sebelum mengubah keranjang. Muat ulang halaman lalu coba lagi.');

        $this->delete(route('shop.cart.clear'))->assertSessionHasErrors(['cart' => $reload]);
        $this->patch(route('shop.zone.update'), ['country_code' => 'US'])->assertSessionHasErrors(['cart' => $reload]);
        $this->delete(route('shop.cart.coupon.destroy'))->assertSessionHasErrors(['cart' => $reload]);
        $this->post(route('shop.cart.coupon.store'), ['code' => 'LAMA10'])->assertSessionHasErrors(['cart' => $reload]);
        $this->post(route('shop.checkout.shipping-address'), $this->address())->assertSessionHasErrors(['cart' => $reload]);
        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->payment->id])->assertSessionHasErrors(['cart' => $reload]);

        $next->refresh();
        $this->assertSame(['IDR', 3, 'LAMA10'], [$next->currency_code, (int) $next->lines()->sum('quantity'), $next->coupon_code], 'Nothing changed on the cart.');
        $this->assertNull(CartCheckout::of($next)->shipping_address);
        $this->assertSame('ID', session('zone_country_code'));
        $this->assertNull(session(CheckoutSession::PAYMENT));
    }

    /**
     * A second zone in dollars, as staff may add one.
     */
    private function sellInDollarsToo(): void
    {
        $usd = Currency::query()->where('code', 'USD')->first()
            ?? Currency::factory()->create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'format' => '$1,234.56']);
        Zone::factory()->create(['is_enabled' => true, 'currency_id' => $usd->id])
            ->countries()->attach(Country::factory()->create(['cca2' => 'US'])->id);
        Cache::flush();
    }

    /**
     * A signed-in tab showing cart A; the app then orders A and fills cart
     * B with three units. The tab is not reloaded.
     *
     * @return array{0: Cart, 1: Cart}
     */
    private function pageShowingCartTheAppOrdered(): array
    {
        $buyer = User::factory()->create();
        $this->actingAs($buyer)->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $this->product->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $shown = Cart::query()->sole();
        $this->get(route('shop.cart'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('cart.id', $shown->id));

        $shown->forceFill(['completed_at' => now()])->save();
        Sanctum::actingAs($buyer);
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 3])->assertOk();
        $next = Cart::query()->whereNull('completed_at')->sole();
        $this->actingAs($buyer, 'web');

        return [$shown, $next];
    }

    /**
     * @return array<string, string>
     */
    private function address(): array
    {
        return [
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
        ];
    }
}
