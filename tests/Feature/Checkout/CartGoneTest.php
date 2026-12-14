<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Cart\ChangeCartLines;
use App\Actions\Checkout\PersistUserShippingAddress;
use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use App\Support\CartGone;
use App\Support\CustomerCart;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * A cart write that holds a cart deleted meanwhile (the account deleted on
 * another device, the nightly prune) stops at the hold (CartLock::hold():
 * CartGone) and is answered as an ended cart: the web goes back to the
 * cart page with a message, the app gets 409. The login merge, which may
 * find either cart gone, carries on without it.
 *
 * Before, the hold returned without the row: an address save then wrote
 * the checkout of a deleted cart (a foreign key error, 23503 on
 * PostgreSQL: a 500), and a line change hit ModelNotFoundException (404).
 */
final class CartGoneTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private int $countryId;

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
        $this->countryId = $country->id;
        Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id])->countries()->attach($country->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);
        Cache::flush();

        $this->product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->product->mutateStock($inventory->id, 10);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $currency->id]);
    }

    public function test_an_address_save_for_a_deleted_cart_stops_at_the_hold(): void
    {
        $cart = $this->customerCart(User::factory()->create());
        Cart::query()->whereKey($cart->id)->delete();

        try {
            CartCheckout::saveAddress($cart, [...$this->address(), 'country_id' => $this->countryId]);
            $this->fail('The address was saved for a deleted cart.');
        } catch (CartGone) {
        }

        $this->assertSame(0, CartCheckout::query()->count(), 'No checkout row for a cart that is gone.');
    }

    public function test_a_web_address_save_that_waited_for_the_deletion_is_an_ended_cart(): void
    {
        $buyer = User::factory()->create();
        $cart = $this->customerCart($buyer);
        $this->actingAs($buyer)->withSession(['zone_country_code' => 'ID']);
        $this->deletedWhileTheSaveWaits($cart);

        $this->post(route('shop.checkout.shipping-address'), [...$this->address(), 'cart_id' => $this->shownCartId()])
            ->assertRedirect(route('shop.cart'))
            ->assertSessionHasErrors(['cart' => __('Keranjangmu sudah tidak ada. Sesi belanjamu mungkin sudah berakhir: muat ulang halaman.')]);
    }

    public function test_an_app_address_save_that_waited_for_the_deletion_is_an_ended_cart(): void
    {
        $buyer = User::factory()->create();
        $cart = $this->customerCart($buyer);
        Sanctum::actingAs($buyer);
        $this->deletedWhileTheSaveWaits($cart);

        $this->postJson('/api/v1/checkout/shipping-address', $this->address())
            ->assertStatus(409)
            ->assertJsonPath('message', __('Keranjangmu sudah tidak ada. Sesi belanjamu mungkin sudah berakhir: muat ulang halaman.'));
    }

    /**
     * The address book and the cart's checkout are written in one
     * transaction (the customer, then the cart): a save refused because the
     * cart is gone leaves the address book as it was.
     *
     * Before, the address-book row and its shipping default were written
     * before the cart was held: a refused save still gave an empty address
     * book a default receiver, which a later checkout applied by itself.
     */
    public function test_a_refused_address_save_leaves_the_address_book_as_it_was(): void
    {
        $buyer = User::factory()->create();
        $cart = $this->customerCart($buyer);
        $this->actingAs($buyer)->withSession(['zone_country_code' => 'ID']);
        $this->deletedWhileTheSaveWaits($cart);

        $this->post(route('shop.checkout.shipping-address'), ['cart_id' => $cart->id, ...$this->address()])->assertSessionHasErrors('cart');
        $this->assertSame(0, $buyer->addresses()->count(), 'Nothing was added to the address book.');

        $buyer = User::factory()->create();
        $cart = $this->customerCart($buyer);
        Sanctum::actingAs($buyer);
        $this->deletedWhileTheSaveWaits($cart);

        $this->postJson('/api/v1/checkout/shipping-address', $this->address())->assertStatus(409);
        $this->assertSame(0, $buyer->addresses()->count(), 'Nothing was added to the app buyer\'s address book.');
    }

    public function test_a_line_change_on_a_deleted_cart_is_an_ended_cart(): void
    {
        $buyer = User::factory()->create();
        $cart = $this->customerCart($buyer);
        $this->deletedBeforeTheChange($cart);
        Sanctum::actingAs($buyer);

        $this->deleteJson('/api/v1/cart')->assertStatus(409);

        $this->actingAs($buyer, 'web')->withSession(['zone_country_code' => 'ID']);
        $cart = $this->customerCart($buyer);
        $this->deletedBeforeTheChange($cart);

        $this->delete(route('shop.cart.clear'), ['cart_id' => $cart->id])
            ->assertRedirect(route('shop.cart'))
            ->assertSessionHasErrors('cart');
    }

    public function test_the_login_merge_carries_on_without_a_guest_cart_deleted_meanwhile(): void
    {
        $buyer = User::factory()->create();
        $guest = Cart::query()->create(['currency_code' => 'IDR']);
        $guest->lines()->create(['purchasable_type' => $this->product->getMorphClass(), 'purchasable_id' => $this->product->id, 'quantity' => 1, 'unit_price_amount' => 50000]);
        Cart::query()->whereKey($guest->id)->delete();

        // No open cart of the customer: the merge would adopt the guest cart.
        resolve(CustomerCart::class)->mergeSessionCart($buyer, $guest);
        $this->assertNull(Cart::query()->find($guest->id));

        // An open cart of the customer: the merge would copy into it.
        $own = $this->customerCart($buyer);
        $guest = Cart::query()->create(['currency_code' => 'IDR']);
        Cart::query()->whereKey($guest->id)->delete();
        resolve(CustomerCart::class)->mergeSessionCart($buyer, $guest);

        $this->assertSame($own->id, resolve(CartSessionManager::class)->current()?->id, 'The session holds the customer\'s cart.');
        $this->assertSame(1, (int) $own->lines()->sum('quantity'));
    }

    private function customerCart(User $buyer): Cart
    {
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $buyer->id, 'zone_id' => Zone::query()->value('id')]);
        $cart->lines()->create(['purchasable_type' => $this->product->getMorphClass(), 'purchasable_id' => $this->product->id, 'quantity' => 1, 'unit_price_amount' => 50000]);

        return $cart;
    }

    /**
     * The account deletion commits while the address save waits for the
     * cart: the save's transaction then finds the cart gone.
     */
    private function deletedWhileTheSaveWaits(Cart $cart): void
    {
        $armed = false;
        $this->app->afterResolving(PersistUserShippingAddress::class, static function () use (&$armed): void {
            $armed = true;
        });
        Event::listen(TransactionBeginning::class, static function () use (&$armed, $cart): void {
            if ($armed) {
                $armed = false;
                Cart::query()->whereKey($cart->id)->delete();
            }
        });
    }

    private function deletedBeforeTheChange(Cart $cart): void
    {
        $this->app->beforeResolving(ChangeCartLines::class, static function () use ($cart): void {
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
