<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use App\Support\CustomerCart;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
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
 * A login merge voids the delivery picked for the customer's cart only when
 * it changes that cart (a line added or the guest coupon carried over), in
 * the transaction that changes it. A merge that moves nothing leaves the
 * courier the buyer picked.
 *
 * Before, every merge voided the delivery after it committed: a second
 * request that found the guest cart already merged, or a guest line whose
 * copy kept failing (each GET /api/v1/cart tried again), erased a courier
 * picked for contents that had not changed.
 */
final class LoginMergeDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private CarrierOption $option;

    private Product $product;

    private User $buyer;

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
        $this->product->mutateStock($inventory->id, 10);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $currency->id]);

        Sanctum::actingAs($this->buyer = User::factory()->create());
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-address', [
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
        ])->assertOk();
        $this->pickDelivery();
    }

    /**
     * Two requests of the same login read the guest cart. The first merges
     * it (the delivery is voided: the contents changed) and the buyer picks
     * the courier again; the second finds the guest cart gone and keeps it.
     */
    public function test_a_merge_that_finds_the_guest_cart_already_merged_keeps_the_delivery_picked_since(): void
    {
        $customer = $this->customerCart();
        $token = $this->guestCartWith($this->product, 1);
        $buyer = $this->buyer;
        $repicked = null;

        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$repicked, $buyer, $token, $customer): void {
            if ($repicked !== null || ! str_contains($query->sql, 'guest_token') || ! in_array($token, $query->bindings, true)) {
                return;
            }

            $repicked = '';
            resolve(CustomerCart::class)->current($buyer, $token);
            $this->assertNull(CartCheckout::of($customer)->shipping_option, 'The merge that moved the line voided the delivery.');
            $this->pickDelivery();
            $repicked = CartCheckout::of($customer)->version();
        });

        resolve(CustomerCart::class)->current($this->buyer, $token);

        $this->assertNotNull($repicked, 'The first merge ran while the second one had read the guest cart.');
        $this->assertSame(2, (int) $customer->lines()->sum('quantity'));
        $this->assertNotEmpty(CartCheckout::of($customer)->shipping_option, 'A merge that moved nothing erased the courier picked after the first one.');
        $this->assertSame($repicked, CartCheckout::of($customer)->version());
    }

    /**
     * A guest line whose copy fails stays in the guest cart, so every cart
     * read with the guest token tries again; none of them voids the courier
     * picked for the customer's unchanged cart.
     */
    public function test_a_guest_line_whose_copy_keeps_failing_leaves_the_picked_delivery(): void
    {
        $customer = $this->customerCart();
        $token = $this->guestCartWith($this->product, 1);
        CartLine::updating(static function (CartLine $line) use ($customer): void {
            if ((int) $line->cart_id === $customer->id) {
                throw new RuntimeException('The copy failed.');
            }
        });
        $picked = CartCheckout::of($customer);

        $this->withHeader('X-Cart-Token', $token)->getJson('/api/v1/cart')->assertOk();
        $this->withHeader('X-Cart-Token', $token)->getJson('/api/v1/cart')->assertOk();

        $this->assertSame(1, (int) $customer->lines()->sum('quantity'));
        $this->assertSame(1, (int) Cart::query()->where('metadata->guest_token', $token)->sole()->lines()->sum('quantity'), 'The guest line that was not copied is kept.');
        $this->assertNotEmpty(CartCheckout::of($customer)->shipping_option, 'A merge that copied nothing voided the delivery.');
        $this->assertSame($picked->version(), CartCheckout::of($customer)->version());
    }

    /**
     * A guest line with nothing left to buy is dropped from the guest cart;
     * the customer's cart is unchanged, so its delivery stays.
     */
    public function test_a_merge_that_only_drops_unbuyable_guest_lines_keeps_the_delivery(): void
    {
        $customer = $this->customerCart();
        $gone = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $token = $this->guestCartWith($gone, 1);
        $gone->delete();
        $picked = CartCheckout::of($customer);

        resolve(CustomerCart::class)->current($this->buyer, $token);

        $this->assertSame(1, (int) $customer->lines()->sum('quantity'));
        $this->assertFalse(Cart::query()->where('metadata->guest_token', $token)->exists(), 'The emptied guest cart is gone.');
        $this->assertSame($picked->version(), CartCheckout::of($customer)->version(), 'A merge that added nothing voided the delivery.');
    }

    /**
     * A merge that adds a line voids the delivery, in its own transaction.
     */
    public function test_a_merge_that_adds_a_line_voids_the_delivery(): void
    {
        $customer = $this->customerCart();
        $token = $this->guestCartWith($this->product, 2);

        resolve(CustomerCart::class)->current($this->buyer, $token);

        $this->assertSame(3, (int) $customer->lines()->sum('quantity'));
        $this->assertNull(CartCheckout::of($customer)->shipping_option);
    }

    private function pickDelivery(): void
    {
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();
    }

    private function customerCart(): Cart
    {
        $cart = Cart::query()->where('customer_id', $this->buyer->id)->whereNull('completed_at')->sole();
        $this->assertNotEmpty(CartCheckout::of($cart)->shipping_option, 'The buyer picked a courier.');

        return $cart;
    }

    private function guestCartWith(Product $product, int $quantity): string
    {
        $token = (string) Str::uuid();
        $guest = Cart::query()->create(['currency_code' => shopper_currency(), 'metadata' => ['guest_token' => $token]]);
        $guest->lines()->create([
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'quantity' => $quantity,
            'unit_price_amount' => 50000,
        ]);

        return $token;
    }
}
