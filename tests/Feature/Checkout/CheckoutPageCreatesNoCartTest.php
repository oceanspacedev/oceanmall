<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Checkout\BuildShippingPackages;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * The checkout page builds the parcels of the cart it renders: reading
 * checkout never creates a cart.
 *
 * Before, BuildShippingPackages read the session's cart again through the
 * creating helper (cartSession()): a cart the app ordered while the page
 * was being built left the buyer a new, empty cart bound to the session.
 */
final class CheckoutPageCreatesNoCartTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_cart_ordered_while_checkout_renders_leaves_no_new_cart(): void
    {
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
        $option = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $zone->paymentMethods()->attach(PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true])->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);
        Cache::flush();
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $product->mutateStock($inventory->id, 10);
        Price::query()->create(['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'amount' => 50000, 'currency_id' => $currency->id]);

        $this->actingAs(User::factory()->create())->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $product->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-address'), [
            'cart_id' => $this->shownCartId(),
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
        ])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $this->checkoutRevision(), 'service_code' => (string) $option->id])->assertSessionHasNoErrors();
        $cart = Cart::query()->sole();

        // The app orders the cart while the page builds its parcels.
        $ordered = false;
        $this->app->beforeResolving(BuildShippingPackages::class, static function () use ($cart, &$ordered): void {
            if (! $ordered) {
                $ordered = true;
                Cart::query()->whereKey($cart->id)->update(['completed_at' => now()]);
            }
        });

        $this->get(route('shop.checkout.index'))->assertOk();

        $this->assertTrue($ordered);
        $this->assertSame([$cart->id], Cart::query()->pluck('id')->all(), 'Rendering checkout created no cart.');
    }
}
