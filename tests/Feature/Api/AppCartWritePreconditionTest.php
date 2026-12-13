<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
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
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * The app's cart-wide writes that name the cart the screen showed
 * (`cart_id`: empty the cart, apply or remove a coupon) find the cart they
 * act on without creating or merging one, compare it with `cart_id`, and
 * check it again once it is held. A refused write changes nothing: not the
 * guest cart, not the account cart. App builds without `cart_id` act on the
 * account's open cart (merging the guest cart first), as before.
 *
 * Before, a clear naming the guest cart merged it into the account cart and
 * only then answered 409 (the guest units were lost or added to the account
 * cart), and a coupon applied or removed from a screen of an ordered cart
 * changed the next cart and voided its courier.
 */
final class AppCartWritePreconditionTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private CarrierOption $option;

    private Zone $zone;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::factory()->create(['cca2' => 'ID']);
        $this->zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $this->zone->countries()->attach($country->id);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $this->zone->carriers()->attach($carrier->id);
        $this->option = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $this->zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);
        Cache::flush();

        $this->product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->product->mutateStock($inventory->id, 50);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $currency->id]);
    }

    public function test_a_clear_naming_the_guest_cart_merges_nothing_into_a_full_account_cart(): void
    {
        [$guest, $account] = $this->guestCartAndAccountCart(guestUnits: 2, accountUnits: 10);

        $this->deleteJson('/api/v1/cart', ['cart_id' => $guest->id])->assertStatus(409);

        $this->assertSame(2, $this->units($guest), 'The guest cart keeps its two units.');
        $this->assertSame(10, $this->units($account));
    }

    public function test_a_clear_naming_the_guest_cart_does_not_grow_the_account_cart(): void
    {
        [$guest, $account] = $this->guestCartAndAccountCart(guestUnits: 2, accountUnits: 1);

        $this->deleteJson('/api/v1/cart', ['cart_id' => $guest->id])->assertStatus(409);

        $this->assertSame(2, $this->units($guest));
        $this->assertSame(1, $this->units($account), 'Not three units on a refused clear.');
    }

    public function test_a_coupon_naming_the_guest_cart_merges_nothing(): void
    {
        [$guest, $account] = $this->guestCartAndAccountCart(guestUnits: 2, accountUnits: 1);
        $this->coupon('HEMAT10');

        $this->postJson('/api/v1/cart/coupon', ['code' => 'HEMAT10', 'cart_id' => $guest->id])->assertStatus(409);
        $this->deleteJson('/api/v1/cart/coupon', ['cart_id' => $guest->id])->assertStatus(409);

        $this->assertSame([2, 1], [$this->units($guest), $this->units($account)]);
        $this->assertNull($account->refresh()->coupon_code);
    }

    public function test_a_coupon_from_a_screen_of_the_ordered_cart_leaves_the_next_cart(): void
    {
        [$shown, $next] = $this->screenShowingCartTheWebsiteOrdered();
        $this->coupon('STALE10');
        $picked = CartCheckout::of($next)->version();

        $this->postJson('/api/v1/cart/coupon', ['code' => 'STALE10', 'cart_id' => $shown->id])
            ->assertStatus(409)
            ->assertJsonPath('message', __('Keranjangmu berubah di perangkat atau tab lain. Muat ulang halaman untuk melihat isinya.'));

        $this->assertNull($next->refresh()->coupon_code, 'The next cart gets no coupon.');
        $this->assertSame($picked, CartCheckout::of($next)->version(), 'Its courier stays picked.');
        $this->assertSame(3, $this->units($next));
    }

    public function test_removing_a_coupon_from_a_screen_of_the_ordered_cart_leaves_the_next_cart(): void
    {
        [$shown, $next] = $this->screenShowingCartTheWebsiteOrdered();
        $this->coupon('NEXT10');
        $this->postJson('/api/v1/cart/coupon', ['code' => 'NEXT10', 'cart_id' => $next->id])->assertOk();

        $this->deleteJson('/api/v1/cart/coupon', ['cart_id' => $shown->id])->assertStatus(409);

        $this->assertSame('NEXT10', $next->refresh()->coupon_code, 'The coupon only the next cart had stays.');
    }

    public function test_a_coupon_naming_the_shown_cart_is_applied_and_removed(): void
    {
        [, $next] = $this->screenShowingCartTheWebsiteOrdered();
        $this->coupon('HEMAT10');

        $this->postJson('/api/v1/cart/coupon', ['code' => 'HEMAT10', 'cart_id' => $next->id])
            ->assertOk()
            ->assertJsonPath('data.coupon_code', 'HEMAT10');
        $this->assertSame('HEMAT10', $next->refresh()->coupon_code);

        $this->deleteJson('/api/v1/cart/coupon', ['cart_id' => $next->id])->assertOk();
        $this->assertNull($next->refresh()->coupon_code);
    }

    public function test_app_builds_without_cart_id_use_the_open_cart_as_before(): void
    {
        [, $next] = $this->screenShowingCartTheWebsiteOrdered();
        $this->coupon('HEMAT10');

        $this->postJson('/api/v1/cart/coupon', ['code' => 'HEMAT10'])->assertOk();
        $this->assertSame('HEMAT10', $next->refresh()->coupon_code);

        $this->deleteJson('/api/v1/cart/coupon')->assertOk();
        $this->assertNull($next->refresh()->coupon_code);
    }

    public function test_a_guest_clear_of_a_cart_an_account_took_meanwhile_changes_nothing(): void
    {
        $token = (string) Str::uuid();
        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 2])
            ->assertOk();
        $guest = Cart::query()->sole();
        $buyer = User::factory()->create();

        // A login on another device adopts the guest cart after this clear
        // found it and before it holds it.
        Event::listen('eloquent.retrieved: '.Cart::class, static function (Cart $cart) use ($guest, $buyer): void {
            static $adopted = false;

            if (! $adopted && $cart->is($guest)) {
                $adopted = true;
                Cart::query()->whereKey($guest->id)->update(['customer_id' => $buyer->id]);
            }
        });

        $this->withHeader('X-Cart-Token', $token)
            ->deleteJson('/api/v1/cart', ['cart_id' => $guest->id])
            ->assertStatus(409);

        $this->assertSame(2, $this->units($guest), "The guest clear does not empty the buyer's cart.");
    }

    /**
     * The app showed a guest cart (two units); the buyer signed in, and the
     * account already has an open cart of the same product. The app still
     * sends its guest token and the guest cart's id.
     *
     * @return array{0: Cart, 1: Cart}
     */
    private function guestCartAndAccountCart(int $guestUnits, int $accountUnits): array
    {
        $token = (string) Str::uuid();
        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => $guestUnits])
            ->assertOk();
        $guest = Cart::query()->sole();

        $buyer = User::factory()->create();
        $account = Cart::query()->create(['currency_code' => 'IDR', 'zone_id' => $this->zone->id, 'customer_id' => $buyer->id]);
        $account->lines()->create(['purchasable_type' => $this->product->getMorphClass(), 'purchasable_id' => $this->product->id, 'quantity' => $accountUnits, 'unit_price_amount' => 50000]);
        Sanctum::actingAs($buyer);

        return [$guest, $account];
    }

    /**
     * The app shows cart A; the website orders A and fills cart B with three
     * units, an address and a courier. The screen is not reloaded.
     *
     * @return array{0: Cart, 1: Cart}
     */
    private function screenShowingCartTheWebsiteOrdered(): array
    {
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);
        $shown = Cart::query()->findOrFail($this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertOk()->json('data.id'));

        $shown->forceFill(['completed_at' => now()])->save();
        $next = Cart::query()->create(['currency_code' => 'IDR', 'zone_id' => $shown->zone_id, 'customer_id' => $buyer->id]);
        $next->lines()->create(['purchasable_type' => $this->product->getMorphClass(), 'purchasable_id' => $this->product->id, 'quantity' => 3, 'unit_price_amount' => 50000]);
        $data = $this->postJson('/api/v1/checkout/shipping-address', [...$this->address(), 'cart_id' => $next->id])->assertOk()->json('data');
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id, 'checkout_revision' => $data['checkout_revision']])->assertOk();
        $this->assertNotNull(CartCheckout::of($next)->shipping_option);

        return [$shown, $next];
    }

    private function coupon(string $code): Discount
    {
        return Discount::query()->create([
            'code' => $code, 'is_active' => true, 'type' => DiscountType::Percentage, 'value' => 10,
            'apply_to' => DiscountApplyTo::Order->value, 'min_required' => DiscountRequirement::None->value,
            'eligibility' => DiscountEligibility::Everyone->value, 'usage_limit' => 10, 'total_use' => 0,
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(),
        ]);
    }

    private function units(Cart $cart): int
    {
        return (int) $cart->lines()->sum('quantity');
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
