<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Cart\ChangeCartLines;
use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use App\Support\NoPriceInCartCurrency;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * No cart line is stored without a price in its cart's currency: an add,
 * a "buy now" and the login merge refuse a product the cart cannot price.
 * The merge leaves such a guest line on the guest cart and tells the buyer
 * which product did not move.
 *
 * Before, Shopper's CartManager stored the line at unit price 0: a guest
 * cart holding a dollar-only product, merged at place order into the
 * buyer's rupiah cart, showed it as free (the order check then refused it).
 */
final class UnpricedLineTest extends TestCase
{
    use RefreshDatabase;

    private Product $dollarOnly;

    private Product $rupiahOnly;

    private Zone $rupiahZone;

    private Zone $dollarZone;

    private PaymentMethod $payment;

    private CarrierOption $option;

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
        $indonesia = Country::factory()->create(['cca2' => 'ID']);
        $this->rupiahZone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $idr->id]);
        $this->rupiahZone->countries()->attach($indonesia->id);
        $this->dollarZone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $usd->id]);
        $this->dollarZone->countries()->attach(Country::factory()->create(['cca2' => 'US'])->id);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $this->dollarZone->carriers()->attach($carrier->id);
        $this->option = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $this->dollarZone->id, 'name' => 'Standard', 'price' => 500, 'is_enabled' => true]);
        $this->payment = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);
        $this->dollarZone->paymentMethods()->attach($this->payment->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $indonesia->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $idr->id]);
        Cache::flush();

        $this->dollarOnly = Product::factory()->standard()->create(['name' => 'Topi Dolar', 'published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->dollarOnly->mutateStock($inventory->id, 10);
        Price::query()->create(['priceable_type' => $this->dollarOnly->getMorphClass(), 'priceable_id' => $this->dollarOnly->id, 'amount' => 699, 'currency_id' => $usd->id]);

        $this->rupiahOnly = Product::factory()->standard()->create(['name' => 'Kaos Rupiah', 'published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->rupiahOnly->mutateStock($inventory->id, 10);
        Price::query()->create(['priceable_type' => $this->rupiahOnly->getMorphClass(), 'priceable_id' => $this->rupiahOnly->id, 'amount' => 50000, 'currency_id' => $idr->id]);
    }

    public function test_place_order_leaves_a_guest_line_the_buyers_cart_cannot_price_on_the_guest_cart(): void
    {
        // A guest in the United States zone fills a dollar cart and checks it out.
        $this->withSession(['zone_country_code' => 'US']);
        $this->post(route('shop.cart.add'), ['product_id' => $this->dollarOnly->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $guest = Cart::query()->sole();
        $this->assertSame('USD', $guest->currency_code);

        // Signed in without the login merge; the account has a rupiah cart.
        $buyer = User::factory()->create();
        $own = $this->rupiahCartOf($buyer);
        $this->actingAs($buyer);

        $this->post(route('shop.checkout.place-order'), [
            'payment_method_id' => $this->payment->id,
            'expected_total' => 699,
            'checkout_revision' => CartCheckout::of($guest)->version(),
        ])->assertSessionHasErrors('order');

        $this->assertStringContainsString('Topi Dolar', (string) session('errors')->first('order'), 'The buyer is told which product stayed behind.');
        $this->assertSame(0, Order::query()->count());
        $this->assertSame([$this->rupiahOnly->id], $own->lines()->pluck('purchasable_id')->all(), 'No free dollar product in the rupiah cart.');
        $this->assertSame(0, CartLine::query()->where('unit_price_amount', 0)->count());
        $this->assertSame([$this->dollarOnly->id], $guest->refresh()->lines()->pluck('purchasable_id')->all(), 'The line stays on the guest cart.');
    }

    public function test_the_web_login_merge_leaves_an_unpriced_guest_line_on_the_guest_cart(): void
    {
        $this->withSession(['zone_country_code' => 'US']);
        $this->post(route('shop.cart.add'), ['product_id' => $this->dollarOnly->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $guest = Cart::query()->sole();
        $buyer = User::factory()->create();
        $own = $this->rupiahCartOf($buyer);

        $this->post(route('login.store'), ['email' => $buyer->email, 'password' => 'password'])->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($buyer);
        $this->assertSame([$this->rupiahOnly->id], $own->lines()->pluck('purchasable_id')->all());
        $this->assertSame(0, CartLine::query()->where('unit_price_amount', 0)->count());
        $this->assertSame([$this->dollarOnly->id], $guest->refresh()->lines()->pluck('purchasable_id')->all());
    }

    public function test_the_app_login_merge_leaves_an_unpriced_guest_line_on_the_guest_cart(): void
    {
        $buyer = User::factory()->create();
        $own = Cart::query()->create(['currency_code' => 'USD', 'zone_id' => $this->dollarZone->id, 'customer_id' => $buyer->id]);
        $own->lines()->create(['purchasable_type' => $this->dollarOnly->getMorphClass(), 'purchasable_id' => $this->dollarOnly->id, 'quantity' => 1, 'unit_price_amount' => 699]);
        $guest = Cart::query()->create(['currency_code' => 'IDR', 'zone_id' => $this->rupiahZone->id, 'metadata' => ['guest_token' => $token = (string) Str::uuid()]]);
        $guest->lines()->create(['purchasable_type' => $this->rupiahOnly->getMorphClass(), 'purchasable_id' => $this->rupiahOnly->id, 'quantity' => 2, 'unit_price_amount' => 50000]);

        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/auth/login', ['email' => $buyer->email, 'password' => 'password'])
            ->assertOk();

        $this->assertSame([$this->dollarOnly->id], $own->lines()->pluck('purchasable_id')->all());
        $this->assertSame(0, CartLine::query()->where('unit_price_amount', 0)->count());
        $this->assertSame([$this->rupiahOnly->id], $guest->refresh()->lines()->pluck('purchasable_id')->all());
    }

    public function test_no_add_path_stores_a_line_its_cart_cannot_price(): void
    {
        $buyer = User::factory()->create();
        $cart = $this->rupiahCartOf($buyer);
        $lines = resolve(ChangeCartLines::class);

        foreach (['add', 'set'] as $method) {
            try {
                $lines->{$method}($cart, $this->dollarOnly, 1);
                $this->fail("{$method}() stored a line without a price.");
            } catch (NoPriceInCartCurrency $e) {
                $this->assertSame(__('Harga produk belum tersedia.'), $e->getMessage());
            }
        }

        Sanctum::actingAs($buyer);
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->dollarOnly->id, 'quantity' => 1, 'replace' => true])->assertStatus(422);

        $this->assertSame([$this->rupiahOnly->id], $cart->lines()->pluck('purchasable_id')->all());
        $this->assertSame(0, CartLine::query()->where('unit_price_amount', 0)->count());
    }

    private function rupiahCartOf(User $buyer): Cart
    {
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'zone_id' => $this->rupiahZone->id, 'customer_id' => $buyer->id]);
        $cart->lines()->create(['purchasable_type' => $this->rupiahOnly->getMorphClass(), 'purchasable_id' => $this->rupiahOnly->id, 'quantity' => 1, 'unit_price_amount' => 50000]);

        return $cart;
    }
}
