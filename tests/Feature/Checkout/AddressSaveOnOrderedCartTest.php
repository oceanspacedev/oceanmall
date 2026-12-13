<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Checkout\PersistUserShippingAddress;
use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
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
 * An address save that waited for its cart while place order held it finds
 * the cart ordered once it holds it, and writes nothing: not the ordered
 * cart's checkout, not the address book. The buyer is told the cart became
 * an order (409 in the app; the web goes back to the cart page).
 *
 * Before, the save went on: it rewrote the ordered cart's checkout and the
 * address-book default, and answered as if the address applied.
 */
final class AddressSaveOnOrderedCartTest extends TestCase
{
    use RefreshDatabase;

    private const string ORDERED = 'Keranjang ini sudah menjadi pesanan. Muat ulang halaman untuk melihat keranjangmu.';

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
        Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id])->countries()->attach($country->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);
        Cache::flush();

        $this->product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->product->mutateStock($inventory->id, 10);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $currency->id]);
    }

    public function test_an_app_address_save_that_waited_for_the_order_writes_nothing(): void
    {
        $buyer = User::factory()->create();
        $cart = $this->customerCart($buyer);
        Sanctum::actingAs($buyer);
        $this->orderedWhileTheSaveWaits($cart);

        $this->postJson('/api/v1/checkout/shipping-address', [...$this->address(), 'cart_id' => $cart->id])
            ->assertStatus(409)
            ->assertJsonPath('message', __(self::ORDERED));

        $this->assertNull(CartCheckout::of($cart)->shipping_address, 'The ordered cart keeps its checkout.');
        $this->assertSame(0, $buyer->addresses()->count(), 'Nothing was added to the address book.');
    }

    public function test_a_web_address_save_that_waited_for_the_order_writes_nothing(): void
    {
        $buyer = User::factory()->create();
        $cart = $this->customerCart($buyer);
        $this->actingAs($buyer)->withSession(['zone_country_code' => 'ID']);
        $this->orderedWhileTheSaveWaits($cart);

        $this->post(route('shop.checkout.shipping-address'), [...$this->address(), 'cart_id' => $this->shownCartId()])
            ->assertRedirect(route('shop.cart'))
            ->assertSessionHasErrors(['cart' => __(self::ORDERED)]);

        $this->assertNull(CartCheckout::of($cart)->shipping_address);
        $this->assertSame(0, $buyer->addresses()->count());
    }

    private function customerCart(User $buyer): Cart
    {
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $buyer->id, 'zone_id' => Zone::query()->value('id')]);
        $cart->lines()->create(['purchasable_type' => $this->product->getMorphClass(), 'purchasable_id' => $this->product->id, 'quantity' => 1, 'unit_price_amount' => 50000]);

        return $cart;
    }

    /**
     * Place order commits while the address save waits for the cart: the
     * save's transaction then finds the cart ordered.
     */
    private function orderedWhileTheSaveWaits(Cart $cart): void
    {
        $armed = false;
        $this->app->afterResolving(PersistUserShippingAddress::class, static function () use (&$armed): void {
            $armed = true;
        });
        Event::listen(TransactionBeginning::class, static function () use (&$armed, $cart): void {
            if ($armed) {
                $armed = false;
                Cart::query()->whereKey($cart->id)->update(['completed_at' => now()]);
            }
        });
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
