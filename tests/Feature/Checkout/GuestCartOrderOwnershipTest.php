<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\CreateOrder;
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
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

/**
 * A signed-in session that still holds a guest cart orders it for the
 * buyer: the order takes the cart under the customer lock, then the cart
 * lock (users → carts), inside its transaction, so a refused order leaves
 * the cart the guest's. A buyer who already has another open cart gets the
 * guest cart merged into it (the login merge) and is asked to check the
 * cart again; the order never adopts a second open cart. A cart deleted
 * before the order holds it is refused as an ended cart, never a 500.
 *
 * Before, CreateOrder wrote the customer onto the guest cart before its
 * transaction: a stale-total refusal left the guest cart adopted, next to
 * the buyer's own open cart, and an account deletion could delete the
 * adopted cart under the order (ModelNotFoundException, a generic error).
 */
final class GuestCartOrderOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private CarrierOption $option;

    private PaymentMethod $payment;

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
        $this->option = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $this->payment = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->paymentMethods()->attach($this->payment->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);
        Cache::flush();

        $this->product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->product->mutateStock($inventory->id, 20);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $currency->id]);
    }

    public function test_a_refused_order_leaves_the_guest_cart_the_guests(): void
    {
        [, $guest] = $this->signedInSessionHoldingGuestCart();

        $this->post(route('shop.checkout.place-order'), [
            'payment_method_id' => $this->payment->id,
            'expected_total' => 1,
            'checkout_revision' => CartCheckout::of($guest)->version(),
        ])->assertSessionHasErrors('order');

        $this->assertSame(0, Order::query()->count());
        $this->assertNull($guest->refresh()->customer_id, 'The refused order adopted nothing.');
        $this->assertNull($guest->completed_at);
    }

    public function test_the_order_of_a_guest_cart_is_the_signed_in_buyers(): void
    {
        [$buyer, $guest] = $this->signedInSessionHoldingGuestCart();

        $this->post(route('shop.checkout.place-order'), [
            'payment_method_id' => $this->payment->id,
            'expected_total' => 65000,
            'checkout_revision' => CartCheckout::of($guest)->version(),
        ])->assertSessionHasNoErrors();

        $order = Order::query()->sole();
        $this->assertSame($buyer->id, (int) $order->customer_id);
        $guest->refresh();
        $this->assertSame([$buyer->id, true], [(int) $guest->customer_id, $guest->completed_at !== null]);
    }

    public function test_a_guest_cart_is_merged_not_ordered_next_to_the_buyers_open_cart(): void
    {
        [$buyer, $guest] = $this->signedInSessionHoldingGuestCart();
        $own = Cart::query()->create(['currency_code' => 'IDR', 'zone_id' => $guest->zone_id, 'customer_id' => $buyer->id]);
        $own->lines()->create(['purchasable_type' => $this->product->getMorphClass(), 'purchasable_id' => $this->product->id, 'quantity' => 2, 'unit_price_amount' => 50000]);

        $this->post(route('shop.checkout.place-order'), [
            'payment_method_id' => $this->payment->id,
            'expected_total' => 65000,
            'checkout_revision' => CartCheckout::of($guest)->version(),
        ])->assertSessionHasErrors('order');

        $this->assertSame(0, Order::query()->count(), 'Nothing is ordered before the buyer sees the merged cart.');
        $this->assertSame([$own->id], Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->pluck('id')->all(), 'The buyer has one open cart.');
        $this->assertSame(3, (int) $own->lines()->sum('quantity'), 'The guest cart\'s unit joined it.');
        $this->assertSame($own->id, session((string) config('shopper.cart.session.key', 'shopper_cart')), 'The session shows it.');
    }

    /**
     * A place order for a checkout that changed since the page showed it
     * merges nothing: the revision is checked before the guest cart joins
     * the buyer's cart.
     *
     * Before, the guest cart was merged first: no order was placed, but the
     * guest cart was gone and the buyer's cart had grown from two units to
     * three.
     */
    public function test_a_stale_place_order_merges_nothing(): void
    {
        [$buyer, $guest] = $this->signedInSessionHoldingGuestCart();
        $stale = CartCheckout::of($guest)->version();
        CartCheckout::forgetDelivery($guest);
        $own = $this->buyersOpenCartOfTwoUnits($buyer, $guest);

        $this->post(route('shop.checkout.place-order'), [
            'payment_method_id' => $this->payment->id,
            'expected_total' => 65000,
            'checkout_revision' => $stale,
        ])->assertSessionHasErrors(['order' => __('Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman.')]);

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(1, (int) $guest->refresh()->lines()->sum('quantity'), 'The guest cart is left as it was.');
        $this->assertSame(2, (int) $own->lines()->sum('quantity'), 'The buyer\'s cart is left as it was.');
    }

    /**
     * The revision is checked again once the merge holds both carts: a
     * delivery voided between the first check and the hold merges nothing.
     */
    public function test_a_checkout_changed_before_the_merge_holds_the_carts_merges_nothing(): void
    {
        [$buyer, $guest] = $this->signedInSessionHoldingGuestCart();
        $own = $this->buyersOpenCartOfTwoUnits($buyer, $guest);
        $armed = true;
        Event::listen(TransactionBeginning::class, static function () use ($guest, &$armed): void {
            if ($armed) {
                $armed = false;
                CartCheckout::forgetDelivery($guest);
            }
        });

        $this->post(route('shop.checkout.place-order'), [
            'payment_method_id' => $this->payment->id,
            'expected_total' => 65000,
            'checkout_revision' => CartCheckout::of($guest)->version(),
        ])->assertSessionHasErrors(['order' => __('Data checkout berubah. Periksa lagi isi keranjang, alamat, dan opsi pengiriman.')]);

        $this->assertFalse($armed, 'The delivery changed while the merge waited.');
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(1, (int) $guest->refresh()->lines()->sum('quantity'), 'The guest cart is left as it was.');
        $this->assertSame(2, (int) $own->lines()->sum('quantity'), 'The buyer\'s cart is left as it was.');
    }

    public function test_the_order_refuses_rather_than_adopts_a_second_open_cart(): void
    {
        [$buyer, $guest] = $this->signedInSessionHoldingGuestCart();
        $own = Cart::query()->create(['currency_code' => 'IDR', 'zone_id' => $guest->zone_id, 'customer_id' => $buyer->id]);
        $stored = CartCheckout::of($guest);

        try {
            resolve(CreateOrder::class)->handle([...$stored->checkout(), 'payment' => [['id' => $this->payment->id, 'driver' => 'manual']]], $guest, 65000, null, $stored->version());
            $this->fail('The order adopted a second open cart.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        $this->assertSame(0, Order::query()->count());
        $this->assertNull($guest->refresh()->customer_id, 'Ownership is unchanged.');
        $this->assertSame([$own->id], Cart::query()->where('customer_id', $buyer->id)->pluck('id')->all());
    }

    public function test_a_cart_deleted_before_the_web_order_holds_it_is_an_ended_cart(): void
    {
        [, $guest] = $this->signedInSessionHoldingGuestCart();
        $this->deleteBeforeTheOrder($guest);

        $response = $this->post(route('shop.checkout.place-order'), [
            'payment_method_id' => $this->payment->id,
            'expected_total' => 65000,
            'checkout_revision' => CartCheckout::of($guest)->version(),
        ]);

        $response->assertSessionHasErrors(['order' => __('Keranjangmu sudah tidak ada. Sesi belanjamu mungkin sudah berakhir: muat ulang halaman.')]);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_cart_deleted_before_the_app_order_holds_it_is_an_ended_cart(): void
    {
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-address', $this->address())->assertOk();
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();
        $this->deleteBeforeTheOrder(Cart::query()->sole());

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 65000])
            ->assertStatus(409)
            ->assertJsonPath('message', __('Keranjangmu sudah tidak ada. Sesi belanjamu mungkin sudah berakhir: muat ulang halaman.'));
        $this->assertSame(0, Order::query()->count());
    }

    /**
     * A guest cart whose session then signs in without the login merge
     * running (the session still holds the guest cart) and checks it out:
     * address saved, courier picked.
     *
     * @return array{0: User, 1: Cart}
     */
    private function signedInSessionHoldingGuestCart(): array
    {
        $this->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $this->product->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $guest = Cart::query()->sole();

        $buyer = User::factory()->create();
        $this->actingAs($buyer);
        $this->post(route('shop.checkout.shipping-address'), [...$this->address(), 'cart_id' => $this->shownCartId()])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $this->checkoutRevision(), 'service_code' => (string) $this->option->id])->assertSessionHasNoErrors();
        $this->assertSame($guest->id, Cart::query()->sole()->id);
        $this->assertNull($guest->refresh()->customer_id, 'The session still holds the guest cart.');
        $this->assertNotNull(CartCheckout::of($guest)->shipping_option);

        return [$buyer, $guest];
    }

    private function buyersOpenCartOfTwoUnits(User $buyer, Cart $guest): Cart
    {
        $own = Cart::query()->create(['currency_code' => 'IDR', 'zone_id' => $guest->zone_id, 'customer_id' => $buyer->id]);
        $own->lines()->create(['purchasable_type' => $this->product->getMorphClass(), 'purchasable_id' => $this->product->id, 'quantity' => 2, 'unit_price_amount' => 50000]);

        return $own;
    }

    /**
     * The account deletion (or the prune) commits after the request read
     * the cart and before the order holds it.
     */
    private function deleteBeforeTheOrder(Cart $cart): void
    {
        $this->app->beforeResolving(CreateOrder::class, static function () use ($cart): void {
            Cart::query()->whereKey($cart->id)->delete();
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
