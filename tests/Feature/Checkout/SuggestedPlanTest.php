<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Warehouse\SuggestAllocation;
use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Zone;
use Tests\Support\StockLocks;
use Tests\TestCase;

/**
 * The allocation plan checkout suggests is a suggestion: it reads stock
 * without locking it, inside a transaction too (the order's reservation locks
 * the product, then its stock). A delivery is stored only with the plan it
 * was quoted for: a cart no warehouse can ship now picks no courier.
 */
final class SuggestedPlanTest extends TestCase
{
    use RefreshDatabase;

    private Inventory $inventory;

    private CarrierOption $option;

    private Product $product;

    private Cart $cart;

    protected function setUp(): void
    {
        parent::setUp();

        $currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $this->option = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $this->inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);

        $this->product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->product->mutateStock($this->inventory->id, 3);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $currency->id]);

        $user = User::factory()->create();
        $this->cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $user->id]);
        CartLine::query()->create([
            'cart_id' => $this->cart->id,
            'purchasable_type' => $this->product->getMorphClass(),
            'purchasable_id' => $this->product->id,
            'quantity' => 2,
            'unit_price_amount' => 50000,
        ]);

        $this->actingAs($user)->withSession([
            config('shopper.cart.session.key', 'shopper_cart') => $this->cart->id,
            'zone_country_code' => 'ID',
        ]);
    }

    public function test_a_plan_suggested_inside_a_transaction_locks_no_stock(): void
    {
        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $plan = DB::transaction(fn () => resolve(SuggestAllocation::class)->handle($this->cart, ['country_id' => 1]));

        $this->assertSame([[$this->inventory->id, 2]], array_map(static fn ($shipment): array => [$shipment->inventory_id, $shipment->lines[0]['qty']], $plan->shipments));
        $this->assertSame([], preg_grep(StockLocks::pattern(), $statements), 'The suggestion reads stock without a lock.');
    }

    public function test_a_cart_no_warehouse_can_ship_now_picks_no_courier(): void
    {
        $this->post(route('shop.checkout.shipping-address'), [
            'cart_id' => $this->shownCartId(),
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'phone_number' => '081234567890',
        ])->assertSessionHasNoErrors();
        $revision = CartCheckout::of($this->cart)->version();

        // Sold out after the courier page loaded.
        $this->product->decreaseStock($this->inventory->id, 3);

        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $revision, 'service_code' => (string) $this->option->id])
            ->assertSessionHasErrors(['service_code' => __('Some items in your cart are no longer in stock. Please update your cart and try again.')]);

        $stored = CartCheckout::of($this->cart);
        $this->assertNull($stored->shipping_option, 'No courier is stored without the plan it was quoted for.');
        $this->assertSame($revision, $stored->version());
    }

    public function test_a_split_pick_for_a_cart_no_warehouse_can_ship_now_is_refused_too(): void
    {
        $this->post(route('shop.checkout.shipping-address'), [
            'cart_id' => $this->shownCartId(),
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'phone_number' => '081234567890',
        ])->assertSessionHasNoErrors();
        $revision = CartCheckout::of($this->cart)->version();
        $this->product->decreaseStock($this->inventory->id, 3);

        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $revision, 'rates' => [$this->inventory->id => (string) $this->option->id]])
            ->assertSessionHasErrors(['rates' => __('Some items in your cart are no longer in stock. Please update your cart and try again.')]);

        $this->assertNull(CartCheckout::of($this->cart)->shipping_option);
    }
}
