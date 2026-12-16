<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * The app's cart-wide writes (empty the cart, save or pick a shipping
 * address) send the cart the screen shows as `cart_id`: once the website or
 * another device ordered that cart, the write is refused (409) and the next
 * cart is left as it is. App builds without `cart_id` act on the account's
 * open cart, as before.
 *
 * Before, DELETE /api/v1/cart emptied the cart the website had just filled,
 * and a shipping address saved from a screen of the ordered cart was stored
 * on the next one and voided its delivery.
 */
final class StaleAppCartWriteTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private CarrierOption $option;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $this->option = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);
        Cache::flush();

        $this->product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->product->mutateStock($inventory->id, 20);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $currency->id]);
    }

    public function test_emptying_the_cart_from_a_screen_of_the_ordered_cart_leaves_the_next_cart(): void
    {
        [$shown, $next] = $this->screenShowingCartTheWebsiteOrdered();

        $this->deleteJson('/api/v1/cart', ['cart_id' => $shown->id])
            ->assertStatus(409)
            ->assertJsonPath('message', __('Keranjangmu berubah di perangkat atau tab lain. Muat ulang halaman untuk melihat isinya.'));
        $this->assertSame(3, (int) $next->lines()->sum('quantity'), 'The cart the screen never showed keeps its lines.');

        $this->deleteJson('/api/v1/cart', ['cart_id' => $next->id])->assertOk()->assertJsonPath('data.lines', []);
        $this->assertSame(0, $next->lines()->count());
    }

    public function test_an_address_from_a_screen_of_the_ordered_cart_changes_nothing(): void
    {
        [$shown, $next, $buyer] = $this->screenShowingCartTheWebsiteOrdered();
        $data = $this->postJson('/api/v1/checkout/shipping-address', [...$this->address(), 'cart_id' => $next->id])->assertOk()->json('data');
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id, 'checkout_revision' => $data['checkout_revision']])->assertOk();
        $picked = CartCheckout::of($next)->version();

        $this->postJson('/api/v1/checkout/shipping-address', [...$this->address(), 'city' => 'Bandung', 'street_address' => 'Jl. Asia Afrika 8', 'cart_id' => $shown->id])
            ->assertStatus(409);
        $saved = $buyer->addresses()->sole();
        $this->postJson('/api/v1/checkout/shipping-address/saved', ['address_id' => $saved->id, 'cart_id' => $shown->id])
            ->assertStatus(409);

        $this->assertSame('Cirebon', CartCheckout::of($next)->shipping_address['city'] ?? null, 'The next cart keeps its address.');
        $this->assertSame($picked, CartCheckout::of($next)->version(), 'And its picked delivery.');
        $this->assertSame(1, $buyer->addresses()->count(), 'Nothing was added to the address book.');
    }

    public function test_an_app_build_without_cart_id_acts_on_the_open_cart_as_before(): void
    {
        [, $next] = $this->screenShowingCartTheWebsiteOrdered();

        $this->postJson('/api/v1/checkout/shipping-address', $this->address())->assertOk();
        $this->assertSame('Cirebon', CartCheckout::of($next)->shipping_address['city'] ?? null);

        $this->deleteJson('/api/v1/cart')->assertOk();
        $this->assertSame(0, $next->lines()->count());
    }

    /**
     * The app sends `cart_id: null` when its screen showed no cart
     * (withShownCart()). Before, the address save created the account's
     * cart and then refused it as "another cart" (409).
     */
    public function test_a_screen_that_showed_no_cart_saves_the_address_of_an_account_without_one(): void
    {
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);

        $this->postJson('/api/v1/checkout/shipping-address', [...$this->address(), 'cart_id' => null])->assertOk();

        $cart = Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->sole();
        $this->assertSame('Cirebon', CartCheckout::of($cart)->shipping_address['city'] ?? null);
    }

    public function test_a_screen_that_showed_no_cart_never_saves_onto_a_cart_with_lines(): void
    {
        [, $next, $buyer] = $this->screenShowingCartTheWebsiteOrdered();

        $this->postJson('/api/v1/checkout/shipping-address', [...$this->address(), 'cart_id' => null])->assertStatus(409);

        $this->assertNull(CartCheckout::of($next)->shipping_address);
        $this->assertSame(0, $buyer->addresses()->count());
    }

    /**
     * The app shows cart A; the website orders A and fills cart B with three
     * units. The screen is not reloaded.
     *
     * @return array{0: Cart, 1: Cart, 2: User}
     */
    private function screenShowingCartTheWebsiteOrdered(): array
    {
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);
        $shown = Cart::query()->findOrFail($this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertOk()->json('data.id'));

        $shown->forceFill(['completed_at' => now()])->save();
        $next = Cart::query()->create(['currency_code' => 'IDR', 'zone_id' => $shown->zone_id, 'customer_id' => $buyer->id]);
        $next->lines()->create(['purchasable_type' => $this->product->getMorphClass(), 'purchasable_id' => $this->product->id, 'quantity' => 3, 'unit_price_amount' => 50000]);

        return [$shown, $next, $buyer];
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
