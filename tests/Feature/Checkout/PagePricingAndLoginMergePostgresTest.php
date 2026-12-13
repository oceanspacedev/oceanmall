<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Cart\Models\CartLineAdjustment;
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
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\TaxRate;
use Shopper\Core\Models\TaxZone;
use Shopper\Core\Models\Zone;
use Tests\PostgresRaceTestCase;

/**
 * Page loads and a login merge next to an order or a coupon change, on
 * PostgreSQL with two real sessions (PostgresRaceTestCase; the second one is
 * cart-race-actor.php). One product at Rp50.000 with PPN 11% and a Rp15.000
 * store delivery: 70.500 without coupon, 64.950 with LAMA10.
 *
 *   - A page load while an order is written: it prices the cart in memory,
 *     so it waits on no lock the order holds and writes nothing. Before, its
 *     Shopper calculate() deleted the line adjustments the order had just
 *     rewritten and waited for the order.
 *   - A coupon removed while a page prices the cart: no adjustment of the
 *     removed coupon is left, and the total the next page shows is the one an
 *     order (also from an app build without expected_total) is charged.
 *     Before, the page inserted LAMA10's adjustment after the removal
 *     committed, the next pages taxed the line as discounted (69.950) and
 *     place order charged 70.500.
 *   - A login merge while the customer's cart is ordered: it waits for the
 *     order at the cart row, holding nothing, then keeps the guest items in
 *     an open cart. Before, it added them to the ordered cart (which the
 *     order had already priced), deleted the guest cart and left the customer
 *     with no open cart.
 */
final class PagePricingAndLoginMergePostgresTest extends PostgresRaceTestCase
{
    private CarrierOption $option;

    private PaymentMethod $payment;

    private Product $product;

    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        // Checkout sells in IDR only (CheckoutCurrency): shopper_currency() is IDR.
        $this->sellInRupiah();
        $currency = Currency::query()->where('code', shopper_currency())->first()
            ?? Currency::factory()->create(['code' => shopper_currency(), 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $this->option = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $this->payment = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->paymentMethods()->attach($this->payment->id);
        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);
        $taxZone = TaxZone::query()->create(['country_id' => $country->id, 'is_tax_inclusive' => false]);
        TaxRate::query()->create(['tax_zone_id' => $taxZone->id, 'name' => 'PPN', 'code' => 'PPN', 'rate' => 11, 'is_default' => true, 'is_combinable' => false]);

        $this->product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->product->mutateStock($inventory->id, 10);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $currency->id]);

        Discount::query()->create([
            'code' => 'LAMA10', 'is_active' => true, 'type' => DiscountType::Percentage, 'value' => 10,
            'apply_to' => DiscountApplyTo::Order->value, 'min_required' => DiscountRequirement::None->value,
            'eligibility' => DiscountEligibility::Everyone->value, 'usage_limit' => null, 'total_use' => 0,
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(),
        ]);

        Sanctum::actingAs($this->buyer = User::factory()->create());
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertOk();
        $this->postJson('/api/v1/cart/coupon', ['code' => 'LAMA10'])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-address', [
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
        ])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();
    }

    public function test_a_page_load_while_the_order_is_written_waits_for_nothing_and_writes_nothing(): void
    {
        $cart = $this->buyerCart();

        $race = $this->orderWhile('insert into "sh_cart_line_adjustments"', $cart, $this->checkout($cart), ['app-checkout', (string) $this->buyer->id]);

        $this->assertTrue($race['paused'], 'The order ran the statement inside its transaction.');
        $this->assertNull($race['error'], 'The order was aborted: '.($race['error']?->getMessage() ?? ''));
        $this->assertNull($race['waited_at'], 'The page load waited for the order at: '.$race['waited_at']);
        $this->assertSame(['status' => 200, 'coupon_code' => 'LAMA10', 'total' => 49950], $race['actor'], 'The page showed the cart as committed before the order: '.$race['actor_output']);
        $this->assertSame('LAMA10', $race['order']->discount_code);
        $this->assertSame(64950, (int) $race['order']->price_amount);
        $this->assertSame(5000, (int) $race['order']->items()->sole()->discount_amount);
    }

    public function test_a_coupon_removed_while_a_page_prices_the_cart_leaves_a_total_the_order_charges(): void
    {
        $cart = $this->buyerCart();
        $connection = DB::getDefaultConnection();
        $removal = $this->actor(['remove-coupon', (string) $cart->id]);
        $removed = false;

        // The page read the cart (with LAMA10); the other session removes the
        // coupon and commits before the page prices the cart.
        DB::listen(function (QueryExecuted $query) use ($connection, $removal, &$removed): void {
            if ($removed || $query->connectionName !== $connection || ! str_starts_with($query->sql, 'select * from "sh_cart_lines"')) {
                return;
            }

            $removed = true;
            $removal->run();
        });

        $this->getJson('/api/v1/checkout')->assertOk();

        $this->assertTrue($removed);
        $this->assertArrayHasKey('outcome', $this->lastJsonLine($removal->getOutput()), 'The removal: '.$removal->getOutput().$removal->getErrorOutput());
        $this->assertNull($cart->fresh()->coupon_code);
        $this->assertSame(0, CartLineAdjustment::query()->count(), 'The removed coupon left an adjustment on the line.');

        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();
        $data = $this->getJson('/api/v1/checkout')->assertOk()->json('data');
        $shown = (int) $data['cart']['totals']['total'] + (int) $data['shipping_option']['amount'];
        $this->assertSame(70500, $shown);

        // An app build that sends no expected_total.
        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id])
            ->assertCreated()
            ->assertJsonPath('data.amount', $shown);
        $this->assertSame(0, (int) Order::query()->sole()->items()->sole()->discount_amount);
    }

    public function test_a_login_merge_while_the_customer_cart_is_ordered_keeps_the_guest_items_in_an_open_cart(): void
    {
        $cart = $this->buyerCart();
        $guest = Cart::query()->create(['currency_code' => shopper_currency(), 'metadata' => ['guest_token' => $token = (string) Str::uuid()]]);
        $guest->lines()->create(['purchasable_type' => $this->product->getMorphClass(), 'purchasable_id' => $this->product->id, 'quantity' => 2, 'unit_price_amount' => 50000]);

        $race = $this->orderWhile('insert into "sh_cart_line_adjustments"', $cart, $this->checkout($cart), ['login-merge', (string) $this->buyer->id, $token]);

        $this->assertTrue($race['paused'], 'The order ran the statement inside its transaction.');
        $this->assertNull($race['error'], 'The order was aborted: '.($race['error']?->getMessage() ?? ''));
        $this->assertNotSame('40P01', $race['actor']['sqlstate'] ?? null, 'The merge deadlocked with the order: '.($race['actor']['message'] ?? ''));
        $this->assertMatchesRegularExpression(
            '/^select "id" from "sh_carts" where "sh_carts"\."id" = (\$1|\d+) limit 1 for update$/',
            (string) $race['waited_at'],
            'The merge waits for the order at the cart row, before it reads or copies a line. Actor: '.$race['actor_output'],
        );
        $this->assertSame($guest->id, $race['actor']['outcome'] ?? null, 'The customer continues with the guest cart: '.$race['actor_output']);

        $this->assertSame(1, (int) $race['order']->items()->sole()->quantity);
        $this->assertSame([1], CartLine::query()->where('cart_id', $cart->id)->pluck('quantity')->map(intval(...))->all(), 'The ordered cart got lines after it was ordered.');
        $open = Cart::query()->where('customer_id', $this->buyer->id)->whereNull('completed_at')->get();
        $this->assertSame([$guest->id], $open->pluck('id')->all(), 'The customer has one open cart, the guest one.');
        $this->assertSame([2], CartLine::query()->where('cart_id', $guest->id)->pluck('quantity')->map(intval(...))->all(), 'The guest items are kept.');
    }

    private function buyerCart(): Cart
    {
        return Cart::query()->where('customer_id', $this->buyer->id)->whereNull('completed_at')->sole();
    }

    /**
     * What app place order hands CreateOrder for the cart: its stored checkout
     * with the manual payment.
     *
     * @return array<string, mixed>
     */
    private function checkout(Cart $cart): array
    {
        return [...CartCheckout::of($cart)->checkout(), 'payment' => [['id' => $this->payment->id, 'driver' => 'manual', 'title' => 'Transfer Bank']]];
    }
}
