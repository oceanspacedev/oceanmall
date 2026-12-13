<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Cart\ApplyCartCoupon;
use App\Actions\Cart\RemoveCartCoupon;
use App\Models\Product;
use App\Models\User;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Cart\Models\Cart;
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
use Tests\TestCase;

/**
 * A cart or checkout page prices the cart in memory and writes nothing: no
 * line adjustment, no tax line. Before, every page load ran Shopper's
 * calculate(), which deletes the line adjustments and inserts new ones for
 * the coupon of the cart the page had read, outside the cart lock. A coupon
 * removed (or replaced) by another tab between that read and the page's
 * pricing left the old coupon's adjustment behind; the next page load taxed
 * the lines as still discounted, place order (which drops the adjustments of
 * a cart without coupon) refused that total with 422, and its rollback put
 * the stale row back, so no reload healed checkout.
 *
 * One product at Rp50.000, PPN 11% on top, Rp15.000 store delivery:
 *   no coupon 50.000 + 5.500 + 15.000 = 70.500
 *   LAMA10    45.000 + 4.950 + 15.000 = 64.950
 *   BARU20    40.000 + 4.400 + 15.000 = 59.400
 *   no coupon, taxed as if LAMA10 still applied: 69.950 (the stuck total)
 */
final class PagePricingIsReadOnlyTest extends TestCase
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

        $taxZone = TaxZone::query()->create(['country_id' => $country->id, 'is_tax_inclusive' => false]);
        TaxRate::query()->create(['tax_zone_id' => $taxZone->id, 'name' => 'PPN', 'code' => 'PPN', 'rate' => 11, 'is_default' => true, 'is_combinable' => false]);

        $this->product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->product->mutateStock($inventory->id, 10);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $currency->id]);

        $this->coupon('LAMA10', 10);
        $this->coupon('BARU20', 20);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function pages(): iterable
    {
        yield 'web cart' => ['web-cart'];
        yield 'web checkout' => ['web-checkout'];
        yield 'app cart' => ['app-cart'];
        yield 'app checkout' => ['app-checkout'];
    }

    #[DataProvider('pages')]
    public function test_a_page_load_writes_no_line_adjustment_or_tax_line(string $page): void
    {
        str_starts_with($page, 'web') ? $this->webCheckout('LAMA10') : $this->appCheckout('LAMA10');
        $writes = [];
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$writes): void {
            if (preg_match('/^(insert into|delete from|update) "sh_cart_line_(adjustments|tax_lines)"/', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        match ($page) {
            'web-cart' => $this->get(route('shop.cart'))->assertOk(),
            'web-checkout' => $this->assertSame(64950, $this->webShownTotal()),
            'app-cart' => $this->getJson('/api/v1/cart')->assertOk()->assertJsonPath('data.totals.total', 49950),
            'app-checkout' => $this->assertSame(64950, $this->appShownTotal()),
        };

        $this->assertSame([], $writes, 'The page wrote the cart\'s pricing rows.');
    }

    /**
     * The app's checkout read the cart with LAMA10; another tab removed the
     * coupon before the page priced it. Picking the courier again, the app
     * shows the total place order charges, with or without expected_total.
     */
    #[DataProvider('appBuilds')]
    public function test_a_coupon_removed_while_the_app_checkout_loads_leaves_a_total_place_order_charges(bool $sendsExpectedTotal): void
    {
        $cart = $this->appCheckout('LAMA10');

        $this->whileThePageReadsTheLines(static fn () => resolve(RemoveCartCoupon::class)->handle(Cart::query()->findOrFail($cart->id)));
        $this->getJson('/api/v1/checkout')->assertOk()->assertJsonPath('data.cart.coupon_code', null);

        $this->assertSame(0, CartLineAdjustment::query()->count(), 'The removed coupon left an adjustment on the line.');
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();
        $shown = $this->appShownTotal();
        $this->assertSame(70500, $shown);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, ...($sendsExpectedTotal ? ['expected_total' => $shown] : [])])
            ->assertCreated()
            ->assertJsonPath('data.amount', $shown);
        $this->assertSame(0, (int) Order::query()->sole()->items()->sole()->discount_amount);
    }

    /**
     * The same race on the web: the next page shows a total place order accepts.
     */
    public function test_a_coupon_removed_while_the_web_checkout_loads_leaves_a_total_place_order_accepts(): void
    {
        $cart = $this->webCheckout('LAMA10');

        $this->whileThePageReadsTheLines(static fn () => resolve(RemoveCartCoupon::class)->handle(Cart::query()->findOrFail($cart->id)));
        $this->get(route('shop.checkout.index'))->assertOk();

        $this->assertSame(0, CartLineAdjustment::query()->count(), 'The removed coupon left an adjustment on the line.');
        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $this->checkoutRevision(), 'service_code' => (string) $this->option->id])->assertSessionHasNoErrors();
        $shown = $this->webShownTotal();
        $this->assertSame(70500, $shown);

        $this->post(route('shop.checkout.place-order'), ['checkout_revision' => $this->checkoutRevision(), 'payment_method_id' => $this->payment->id, 'expected_total' => $shown])
            ->assertSessionHasNoErrors();
        $this->assertSame($shown, (int) Order::query()->sole()->price_amount);
    }

    /**
     * Another tab replaced LAMA10 with BARU20 after the page read the cart:
     * the page shows the coupon the cart has and its total, and the line
     * keeps only BARU20's adjustment.
     */
    #[DataProvider('appBuilds')]
    public function test_a_coupon_replaced_while_the_app_checkout_loads_shows_the_stored_coupon(bool $sendsExpectedTotal): void
    {
        $cart = $this->appCheckout('LAMA10');

        $this->whileThePageReadsTheLines(static fn () => resolve(ApplyCartCoupon::class)->handle(Cart::query()->findOrFail($cart->id), Discount::query()->where('code', 'BARU20')->sole()));
        $this->getJson('/api/v1/checkout')
            ->assertOk()
            ->assertJsonPath('data.cart.coupon_code', 'BARU20')
            ->assertJsonPath('data.cart.totals.discount', 10000)
            ->assertJsonPath('data.cart.totals.total', 44400);

        $this->assertSame(['BARU20'], CartLineAdjustment::query()->pluck('code')->unique()->values()->all());
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();
        $shown = $this->appShownTotal();
        $this->assertSame(59400, $shown);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, ...($sendsExpectedTotal ? ['expected_total' => $shown] : [])])
            ->assertCreated()
            ->assertJsonPath('data.amount', $shown);
        $this->assertSame('BARU20', Order::query()->sole()->discount_code);
    }

    /**
     * An adjustment row an earlier race (or a refused order's rollback) left
     * on a cart without coupon prices nothing: the page shows the total place
     * order charges, and an order of it carries no discount.
     */
    public function test_an_adjustment_left_on_a_cart_without_coupon_changes_no_total(): void
    {
        $cart = $this->appCheckout();
        $this->leaveAdjustment($cart, 'LAMA10', 5000);

        $shown = $this->appShownTotal();
        $this->assertSame(70500, $shown);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => $shown])
            ->assertCreated()
            ->assertJsonPath('data.amount', $shown);
        $this->assertSame(0, (int) Order::query()->sole()->items()->sole()->discount_amount);
    }

    public function test_an_adjustment_left_on_a_web_cart_without_coupon_changes_no_total(): void
    {
        $cart = $this->webCheckout();
        $this->leaveAdjustment($cart, 'LAMA10', 5000);

        $shown = $this->webShownTotal();
        $this->assertSame(70500, $shown);

        $this->post(route('shop.checkout.place-order'), ['checkout_revision' => $this->checkoutRevision(), 'payment_method_id' => $this->payment->id, 'expected_total' => $shown])
            ->assertSessionHasNoErrors();
        $this->assertSame($shown, (int) Order::query()->sole()->price_amount);
    }

    /**
     * An order recomputes the adjustments from the cart it locked: a row of
     * another coupon left beside BARU20's never reaches the order.
     */
    public function test_an_order_carries_only_the_adjustments_of_the_coupon_it_was_placed_with(): void
    {
        $cart = $this->appCheckout('BARU20');
        $this->leaveAdjustment($cart, 'LAMA10', 5000);

        $shown = $this->appShownTotal();
        $this->assertSame(59400, $shown);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id])
            ->assertCreated()
            ->assertJsonPath('data.amount', $shown);
        $this->assertSame(10000, (int) Order::query()->sole()->items()->sole()->discount_amount);
    }

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function appBuilds(): iterable
    {
        yield 'app build sending expected_total' => [true];
        yield 'old app build without expected_total' => [false];
    }

    /**
     * Runs $meanwhile once, when the next request first reads the cart's
     * lines: after it read the cart, before it priced it.
     */
    private function whileThePageReadsTheLines(Closure $meanwhile): void
    {
        $done = false;

        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$done, $meanwhile): void {
            if ($done || ! str_starts_with($query->sql, 'select * from "sh_cart_lines"')) {
                return;
            }

            $done = true;
            $meanwhile();
        });
    }

    private function leaveAdjustment(Cart $cart, string $code, int $amount): void
    {
        CartLineAdjustment::query()->insert([
            'cart_line_id' => $cart->lines()->sole()->id,
            'amount' => $amount,
            'code' => $code,
            'discount_id' => Discount::query()->where('code', $code)->value('id'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function appCheckout(?string $coupon = null): Cart
    {
        Sanctum::actingAs($buyer = User::factory()->create());
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertOk();

        if ($coupon !== null) {
            $this->postJson('/api/v1/cart/coupon', ['code' => $coupon])->assertOk();
        }

        $this->postJson('/api/v1/checkout/shipping-address', $this->address())->assertOk();
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();

        return Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->sole();
    }

    private function webCheckout(?string $coupon = null): Cart
    {
        $this->actingAs($buyer = User::factory()->create())->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $this->product->id, 'quantity' => 1])->assertSessionHasNoErrors();

        if ($coupon !== null) {
            $this->post(route('shop.cart.coupon.store'), ['cart_id' => $this->shownCartId(), 'code' => $coupon])->assertSessionHasNoErrors();
        }

        $this->post(route('shop.checkout.shipping-address'), [...$this->address(), 'cart_id' => $this->shownCartId()])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $this->checkoutRevision(), 'service_code' => (string) $this->option->id])->assertSessionHasNoErrors();

        return Cart::query()->where('customer_id', $buyer->id)->whereNull('completed_at')->sole();
    }

    /** What the app shows as the order total: goods plus the picked courier. */
    private function appShownTotal(): int
    {
        $data = $this->getJson('/api/v1/checkout')->assertOk()->json('data');

        return (int) $data['cart']['totals']['total'] + (int) ($data['shipping_option']['amount'] ?? 0);
    }

    private function webShownTotal(): int
    {
        $total = null;

        $this->get(route('shop.checkout.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$total): void {
                $props = $page->toArray()['props'];
                $delivery = collect($props['deliveryOptions'])
                    ->first(fn (array $option): bool => (string) $option['service_code'] === (string) $props['selectedDeliveryOption']);
                $total = (int) $props['cartContext']['total'] + (int) ($delivery['amount'] ?? 0);
            });

        return (int) $total;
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

    private function coupon(string $code, int $percent): void
    {
        Discount::query()->create([
            'code' => $code, 'is_active' => true, 'type' => DiscountType::Percentage, 'value' => $percent,
            'apply_to' => DiscountApplyTo::Order->value, 'min_required' => DiscountRequirement::None->value,
            'eligibility' => DiscountEligibility::Everyone->value, 'usage_limit' => null, 'total_use' => 0,
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(),
        ]);
    }
}
