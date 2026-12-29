<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Checkout\AttachCartShippingAddress;
use App\Models\Product;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Cart\Actions\CreateOrderFromCartAction;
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
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\TaxRate;
use Shopper\Core\Models\TaxZone;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * A-SF-01: place order charges the total the buyer confirmed, or refuses.
 * Cart lines keep the price from the moment they were added and CreateOrder
 * charges the live price: a price raised (or a promo ended) between the
 * checkout page and the click was charged without the buyer seeing it.
 */
final class ExpectedTotalTest extends TestCase
{
    use RefreshDatabase;

    private CarrierOption $option;

    private PaymentMethod $payment;

    private Inventory $inventory;

    private Currency $currency;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $manifest = public_path('build/manifest.json');
        $this->withHeader('X-Inertia-Version', file_exists($manifest) ? hash_file('xxh128', $manifest) : '');

        $this->currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::factory()->create(['cca2' => 'ID']);

        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $this->currency->id]);
        $zone->countries()->attach($country->id);

        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);

        $this->option = CarrierOption::query()->create([
            'carrier_id' => $carrier->id,
            'zone_id' => $zone->id,
            'name' => 'Reguler',
            'price' => 15000,
            'is_enabled' => true,
        ]);

        $this->payment = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->paymentMethods()->attach($this->payment->id);

        $this->inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);

        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $this->currency->id]);
        Cache::flush();
    }

    public function test_web_refuses_a_raised_price_and_the_page_then_shows_the_new_total(): void
    {
        $product = $this->stockedProduct(100000);
        $this->actingAs(User::factory()->create())->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $product->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-address'), [...$this->address(), 'cart_id' => $this->shownCartId()])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $this->checkoutRevision(), 'service_code' => (string) $this->option->id])->assertSessionHasNoErrors();

        $this->assertSame(115000, $this->webShownTotal());

        $this->setPrice($product, 150000);

        $this->post(route('shop.checkout.place-order'), ['checkout_revision' => $this->checkoutRevision(), 'payment_method_id' => $this->payment->id, 'expected_total' => 115000])
            ->assertSessionHasErrors(['order' => 'Harga di keranjangmu berubah. Total pesananmu sekarang Rp165.000. Periksa lagi sebelum membuat pesanan.']);
        $this->assertSame(0, Order::query()->count());

        $this->assertSame(165000, $this->webShownTotal());

        $this->post(route('shop.checkout.place-order'), ['checkout_revision' => $this->checkoutRevision(), 'payment_method_id' => $this->payment->id, 'expected_total' => 165000])
            ->assertSessionHasNoErrors();
        $this->assertSame(165000, (int) Order::query()->sole()->price_amount);
    }

    /**
     * The answer to the first submit was lost, or the buyer went back: the same
     * page submitted again opens its order instead of an empty cart.
     */
    public function test_web_opens_the_order_a_page_submitted_again_already_became(): void
    {
        $product = $this->stockedProduct(100000);
        $buyer = User::factory()->create();
        $this->actingAs($buyer)->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $product->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-address'), [...$this->address(), 'cart_id' => $this->shownCartId()])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $this->checkoutRevision(), 'service_code' => (string) $this->option->id])->assertSessionHasNoErrors();
        $submit = ['checkout_revision' => $this->checkoutRevision(), 'payment_method_id' => $this->payment->id, 'expected_total' => 115000];

        $this->post(route('shop.checkout.place-order'), $submit)->assertSessionHasNoErrors();
        $order = Order::query()->sole();

        $this->post(route('shop.checkout.place-order'), $submit)
            ->assertRedirect(route('account.orders.show', $order))
            ->assertSessionHasNoErrors();

        // The next cart, already started in another tab, is left alone.
        $this->post(route('shop.cart.add'), ['product_id' => $product->id, 'quantity' => 2])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.place-order'), $submit)->assertRedirect(route('account.orders.show', $order));

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(2, (int) Cart::query()->whereNull('completed_at')->sole()->lines()->sole()->quantity);

        // Someone else who names that cart learns nothing about its order.
        $this->actingAs(User::factory()->create())
            ->post(route('shop.checkout.place-order'), $submit)
            ->assertSessionHasErrors('order');
    }

    /** Two tabs: the other one's order is written while this submit asks for the rates. */
    public function test_web_opens_the_order_another_tab_placed_during_this_submit(): void
    {
        $product = $this->stockedProduct(100000);
        $this->actingAs(User::factory()->create())->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $product->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-address'), [...$this->address(), 'cart_id' => $this->shownCartId()])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $this->checkoutRevision(), 'service_code' => (string) $this->option->id])->assertSessionHasNoErrors();
        $revision = $this->checkoutRevision();

        $done = false;
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$done): void {
            // Today's prices are read before the order's transaction holds the cart.
            if ($done || DB::transactionLevel() !== 1 || ! str_starts_with($query->sql, 'select * from "sh_currencies"')) {
                return;
            }

            $done = true;
            $cart = Cart::query()->sole();
            Order::factory()->create(['customer_id' => $cart->customer_id, 'metadata' => json_encode(['cart_id' => $cart->id])]);
            $cart->forceFill(['completed_at' => now()])->save();
        });

        $this->post(route('shop.checkout.place-order'), ['checkout_revision' => $revision, 'payment_method_id' => $this->payment->id, 'expected_total' => 115000])
            ->assertRedirect(route('account.orders.show', Order::query()->sole()))
            ->assertSessionHasNoErrors();
        $this->assertTrue($done);
    }

    public function test_web_asks_for_the_courier_again_when_its_quote_changed_since_it_was_picked(): void
    {
        $product = $this->stockedProduct(100000);
        $this->actingAs(User::factory()->create())->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $product->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-address'), [...$this->address(), 'cart_id' => $this->shownCartId()])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $this->checkoutRevision(), 'service_code' => (string) $this->option->id])->assertSessionHasNoErrors();

        // The page would show the new quote while the order charges the picked 15.000.
        $this->option->update(['price' => 20000]);

        $this->get(route('shop.checkout.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('step', 2)->where('selectedDeliveryOption', null));
    }

    public function test_app_asks_for_the_courier_again_when_its_quote_changed_or_disappeared(): void
    {
        $this->appCheckout($this->stockedProduct(100000));

        $this->option->update(['price' => 20000]);

        $data = $this->getJson('/api/v1/checkout')->assertOk()->json('data');
        $this->assertSame(20000, $data['shipping_rates'][0]['amount']);
        $this->assertNull($data['shipping_option']);

        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();
        $this->option->update(['is_enabled' => false]);

        $this->getJson('/api/v1/checkout')->assertOk()->assertJsonPath('data.shipping_option', null);
        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 120000])
            ->assertUnprocessable();
        $this->assertSame(0, Order::query()->count());
    }

    public function test_app_refuses_a_raised_price_and_checkout_then_shows_the_new_total(): void
    {
        $product = $this->stockedProduct(100000);
        $this->appCheckout($product);

        $this->assertSame(115000, $this->appShownTotal());

        $this->setPrice($product, 150000);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 115000])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Harga di keranjangmu berubah. Total pesananmu sekarang Rp165.000. Periksa lagi sebelum membuat pesanan.');
        $this->assertSame(0, Order::query()->count());

        $this->assertSame(165000, $this->appShownTotal());

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 165000])
            ->assertCreated()
            ->assertJsonPath('data.amount', 165000);
    }

    /**
     * Staff delete a product's price while it stays published, after the
     * buyer saw the checkout: the line still holds the price it was added at,
     * which is no price the catalog sells at today. The order is refused,
     * on web and in the app, instead of charging that old price.
     */
    public function test_place_order_refuses_a_product_whose_price_was_deleted(): void
    {
        $product = $this->stockedProduct(100000);
        $this->webCheckout($product);
        $revision = $this->checkoutRevision();

        $this->deletePrice($product);

        $this->post(route('shop.checkout.place-order'), ['checkout_revision' => $revision, 'payment_method_id' => $this->payment->id, 'expected_total' => 115000])
            ->assertSessionHasErrors(['order' => 'Harga produk belum tersedia.']);
        $this->assertSame(0, Order::query()->count());

        $other = $this->stockedProduct(100000);
        $this->appCheckout($other);

        $this->deletePrice($other);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 115000])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Harga produk belum tersedia.');
        $this->assertSame(0, Order::query()->count());
    }

    /**
     * A refused order changes nothing: the catalog price it compared against
     * is written to the cart only in the order's transaction, which the
     * refusal rolls back. Before, place order wrote the new unit price before
     * it took the cart lock, so a refused submit still repriced the cart.
     */
    public function test_a_refused_order_leaves_the_cart_s_prices_as_they_were(): void
    {
        $product = $this->stockedProduct(100000);
        $this->appCheckout($product);
        $cart = Cart::query()->sole();
        $this->assertSame(115000, $this->appShownTotal());

        $this->setPrice($product, 150000);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 115000])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Harga di keranjangmu berubah. Total pesananmu sekarang Rp165.000. Periksa lagi sebelum membuat pesanan.');

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(100000, (int) $cart->lines()->sole()->unit_price_amount, 'The refused order repriced the cart.');
    }

    public function test_app_builds_that_send_no_expected_total_still_place_orders(): void
    {
        $product = $this->stockedProduct(100000);
        $this->appCheckout($product);

        $this->setPrice($product, 150000);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id])
            ->assertCreated()
            ->assertJsonPath('data.amount', 165000);
    }

    public function test_a_promo_that_ended_before_the_click_is_reported_and_nothing_is_charged(): void
    {
        Discount::query()->create([
            'code' => 'RAME10', 'is_active' => true, 'type' => DiscountType::Percentage, 'value' => 10,
            'apply_to' => DiscountApplyTo::Order->value, 'min_required' => DiscountRequirement::None->value,
            'eligibility' => DiscountEligibility::Everyone->value, 'usage_limit' => 10, 'total_use' => 0,
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(),
        ]);
        $product = $this->stockedProduct(100000);
        $this->appCheckout($product, coupon: 'RAME10');

        $this->assertSame(105000, $this->appShownTotal());

        Discount::query()->where('code', 'RAME10')->update(['is_active' => false]);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 105000])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Kode promo RAME10 sudah tidak berlaku. Total pesananmu sekarang Rp115.000. Periksa lagi sebelum membuat pesanan.');
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(115000, $this->appShownTotal());
    }

    public function test_a_promo_that_ends_while_the_order_is_written_is_never_committed(): void
    {
        $endsAt = now()->addMinute();
        $this->coupon('JAM10', endsAt: $endsAt);
        $this->appCheckout($this->stockedProduct(100000), coupon: 'JAM10');
        $this->assertSame(105000, $this->appShownTotal());

        // Shopper's order writer prices the cart again: the promo ends between the two.
        Cart::retrieved(static function () use ($endsAt): void {
            if (in_array(CreateOrderFromCartAction::class, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'class'), true)) {
                Carbon::setTestNow($endsAt->copy()->addSecond());
            }
        });

        try {
            $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 105000])
                ->assertStatus(422)
                ->assertJsonPath('message', 'Kode promo JAM10 sudah tidak berlaku. Total pesananmu sekarang Rp115.000. Periksa lagi sebelum membuat pesanan.');
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, (int) Discount::query()->where('code', 'JAM10')->value('total_use'));
    }

    public function test_web_refuses_an_order_without_the_confirmed_total(): void
    {
        $product = $this->stockedProduct(100000);
        $this->webCheckout($product);

        foreach ([[], ['expected_total' => null]] as $total) {
            $this->post(route('shop.checkout.place-order'), ['checkout_revision' => $this->checkoutRevision(), 'payment_method_id' => $this->payment->id, ...$total])
                ->assertSessionHasErrors('expected_total');
        }

        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_total_sent_as_digits_is_compared_as_rupiah(): void
    {
        $this->webCheckout($this->stockedProduct(100000));
        $this->post(route('shop.checkout.place-order'), ['checkout_revision' => $this->checkoutRevision(), 'payment_method_id' => $this->payment->id, 'expected_total' => '115000'])
            ->assertSessionHasNoErrors();

        $this->appCheckout($this->stockedProduct(100000));
        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => '115000'])
            ->assertCreated();

        $this->assertSame([115000, 115000], Order::query()->orderBy('id')->pluck('price_amount')->map(fn ($amount): int => (int) $amount)->all());
    }

    public function test_app_refuses_an_explicit_empty_total(): void
    {
        $this->appCheckout($this->stockedProduct(100000));

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expected_total');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_an_order_whose_final_total_leaves_the_payment_method_range_is_refused(): void
    {
        $this->requireModules('Komerce');
        config(['komerce.payment_api_key' => '', 'komerce.qrisly_api_key' => 'test-only', 'komerce.qrisly_qris_id' => '18', 'komerce.qrisly_unique_amount' => false]);
        $this->payment->update(['title' => 'QRIS', 'slug' => 'komerce-qris', 'driver' => 'komerce', 'metadata' => json_encode(['payment_type' => 'qris'])]);
        $product = $this->stockedProduct(9985000);
        $this->appCheckout($product);
        $this->assertSame(10000000, $this->appShownTotal());

        // An app build without expected_total, after a Rp1 price rise.
        $this->setPrice($product, 9985001);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'QRIS hanya untuk total maksimal Rp10.000.000. Pilih metode lain.');
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(10, $product->fresh()->stock);
    }

    public function test_a_lapsed_promo_is_cleared_on_review_so_the_shown_total_can_be_confirmed(): void
    {
        $taxZone = TaxZone::query()->create(['country_id' => $this->inventory->country_id, 'is_tax_inclusive' => false]);
        TaxRate::query()->create(['tax_zone_id' => $taxZone->id, 'name' => 'PPN', 'code' => 'PPN', 'rate' => 11, 'is_default' => true, 'is_combinable' => false]);
        $discount = $this->coupon('PPN10');
        $this->appCheckout($this->stockedProduct(100000), coupon: 'PPN10');
        $this->assertSame(114900, $this->appShownTotal());

        $discount->update(['is_active' => false]);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 114900])
            ->assertUnprocessable();

        // 100.000 + 11% PPN + 15.000 shipping, nothing left of the promo.
        $this->assertSame(126000, $this->appShownTotal());
        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 126000])
            ->assertCreated()
            ->assertJsonPath('data.amount', 126000);
    }

    public function test_a_promo_dropped_at_order_time_is_named_even_when_the_total_did_not_change(): void
    {
        $discount = $this->coupon('IMPAS10');
        $product = $this->stockedProduct(100000);
        $this->appCheckout($product, coupon: 'IMPAS10');
        $this->assertSame(105000, $this->appShownTotal());

        $discount->update(['is_active' => false]);
        $this->setPrice($product, 90000);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 105000])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Kode promo IMPAS10 sudah tidak berlaku. Total pesananmu sekarang Rp105.000. Periksa lagi sebelum membuat pesanan.');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_promo_that_ran_out_is_named_with_the_new_total(): void
    {
        $discount = $this->coupon('HABIS10', limit: 1);
        $this->appCheckout($this->stockedProduct(100000), coupon: 'HABIS10');

        // Another buyer takes the last use.
        $discount->update(['total_use' => 1]);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 105000])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Kode promo HABIS10 sudah tidak berlaku. Total pesananmu sekarang Rp115.000. Periksa lagi sebelum membuat pesanan.');
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(1, (int) $discount->fresh()->total_use);
    }

    public function test_a_promo_that_ends_after_it_was_checked_is_neither_redeemed_nor_left_on_the_items(): void
    {
        $endsAt = now()->addMinute();
        $discount = $this->coupon('TIMED10', endsAt: $endsAt);
        $product = $this->stockedProduct(100000);
        $this->appCheckout($product, coupon: 'TIMED10');
        $this->assertSame(105000, $this->appShownTotal());

        // 90.000 + 15.000 without the promo is the total the buyer confirmed
        // with it, and the promo ends once checked, before the order is priced.
        $this->setPrice($product, 90000);
        $this->app->resolving(AttachCartShippingAddress::class, static function () use ($endsAt): void {
            Carbon::setTestNow($endsAt->copy()->addSecond());
        });

        try {
            $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 105000])
                ->assertUnprocessable()
                ->assertJsonPath('message', 'Kode promo TIMED10 sudah tidak berlaku. Total pesananmu sekarang Rp105.000. Periksa lagi sebelum membuat pesanan.');
            $this->assertSame(0, Order::query()->count());
            $this->assertSame(0, (int) $discount->fresh()->total_use);

            $this->assertSame(105000, $this->appShownTotal());
            $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 105000])
                ->assertCreated();
        } finally {
            Carbon::setTestNow();
        }

        $order = Order::query()->sole();
        $this->assertNull($order->discount_id);
        $this->assertSame(0, (int) $order->items()->sole()->discount_amount);
        $this->assertSame(0, (int) $discount->fresh()->total_use);
    }

    public function test_a_promo_that_ends_while_the_order_is_written_is_refused_with_the_price_without_it(): void
    {
        $endsAt = now()->addMinute();
        $this->coupon('CLOCKPPN', endsAt: $endsAt);
        $taxZone = TaxZone::query()->create(['country_id' => $this->inventory->country_id, 'is_tax_inclusive' => false]);
        TaxRate::query()->create(['tax_zone_id' => $taxZone->id, 'name' => 'PPN', 'code' => 'PPN', 'rate' => 11, 'is_default' => true, 'is_combinable' => false]);
        $this->appCheckout($this->stockedProduct(100000), coupon: 'CLOCKPPN');
        $this->assertSame(114900, $this->appShownTotal());

        Cart::retrieved(static function () use ($endsAt): void {
            if (in_array(CreateOrderFromCartAction::class, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'class'), true)) {
                Carbon::setTestNow($endsAt->copy()->addSecond());
            }
        });

        try {
            // 100.000 + 11% PPN + 15.000 shipping: what checkout shows next.
            $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 114900])
                ->assertUnprocessable()
                ->assertJsonPath('message', 'Kode promo CLOCKPPN sudah tidak berlaku. Total pesananmu sekarang Rp126.000. Periksa lagi sebelum membuat pesanan.');
            $this->assertSame(126000, $this->appShownTotal());
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_local_courier_switched_off_after_review_is_picked_again(): void
    {
        $this->appCheckout($this->stockedProduct(100000));
        $this->assertSame(115000, $this->appShownTotal());

        $this->option->update(['is_enabled' => false]);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 115000])
            ->assertUnprocessable();
        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_store_courier_withdrawn_from_the_zone_is_picked_again(): void
    {
        $this->appCheckout($this->stockedProduct(100000));
        $this->assertSame(115000, $this->appShownTotal());

        // Still switched on at its price, but no longer delivering to this zone.
        Zone::query()->findOrFail($this->option->zone_id)->carriers()->detach($this->option->carrier_id);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 115000])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Opsi pengiriman yang dipilih sudah tidak tersedia.');
        $this->assertSame(0, Order::query()->count());
    }

    #[DataProvider('zoneWithdrawals')]
    public function test_web_places_no_order_to_a_destination_the_zone_stopped_serving(string $withdrawal): void
    {
        $this->webCheckout($this->stockedProduct(100000));
        $this->assertSame(115000, $this->webShownTotal());

        $this->withdrawZone($withdrawal);

        $this->post(route('shop.checkout.place-order'), ['checkout_revision' => $this->checkoutRevision(), 'payment_method_id' => $this->payment->id, 'expected_total' => 115000])
            ->assertSessionHasErrors();
        $this->assertSame(0, Order::query()->count());
    }

    #[DataProvider('zoneWithdrawals')]
    public function test_app_places_no_order_to_a_destination_the_zone_stopped_serving(string $withdrawal): void
    {
        $this->appCheckout($this->stockedProduct(100000));
        $this->assertSame(115000, $this->appShownTotal());

        $this->withdrawZone($withdrawal);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 115000])
            ->assertUnprocessable();
        $this->assertSame(0, Order::query()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function zoneWithdrawals(): array
    {
        return ['zone switched off' => ['disabled'], 'country taken out of the zone' => ['country-removed']];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function hostedQrisChannels(): array
    {
        return ['Midtrans Snap' => ['midtrans', 'other_qris'], 'Xendit Invoice' => ['xendit', 'QRIS']];
    }

    #[DataProvider('hostedQrisChannels')]
    public function test_a_hosted_page_opened_on_qris_alone_stops_at_ten_million(string $driver, string $channel): void
    {
        match ($driver) {
            'midtrans' => $this->requireModules('Midtrans'),
            'xendit' => $this->requireModules('Xendit'),
        };
        config([
            'shopper.payment.provider' => $driver,
            "shopper.payment.drivers.{$driver}.enabled" => true,
            'xendit.secret_key' => 'xnd_development_fixture',
            'midtrans.server_key' => 'SB-Mid-server-test',
            'midtrans.client_key' => 'SB-Mid-client-test',
            'midtrans.is_production' => false,
        ]);
        // Staff set the channel only: the provider still opens its page on QRIS alone.
        $this->payment->update(['slug' => $driver.'-qris', 'title' => 'QRIS', 'driver' => $driver, 'metadata' => json_encode(['channel_code' => $channel])]);
        $this->appCheckout($this->stockedProduct(9985001));

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 10000001])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'QRIS hanya untuk total maksimal Rp10.000.000. Pilih metode lain.');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_qris_above_ten_million_is_refused_before_the_order_whoever_issues_it(): void
    {
        // A QRIS-only method of any driver: here the store's own static QRIS.
        $this->payment->update(['title' => 'QRIS', 'metadata' => json_encode(['payment_type' => 'qris'])]);
        $product = $this->stockedProduct(9985001);
        $this->appCheckout($product);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 10000001])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'QRIS hanya untuk total maksimal Rp10.000.000. Pilih metode lain.');
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(10, $product->fresh()->stock);

        // A method that is not QRIS-only takes the same total.
        $this->payment->update(['title' => 'Transfer Bank', 'metadata' => null]);
        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 10000001])
            ->assertCreated();
    }

    public function test_the_app_is_told_why_its_promo_and_prices_changed(): void
    {
        $discount = $this->coupon('PROMOHILANG');
        $product = $this->stockedProduct(100000);
        $this->appCheckout($product, coupon: 'PROMOHILANG');
        $this->assertSame(105000, $this->appShownTotal());

        $this->setPrice($product, 90000);
        $discount->update(['is_active' => false]);

        $this->getJson('/api/v1/checkout')
            ->assertOk()
            ->assertJsonPath('data.cart.coupon_code', null)
            ->assertJsonPath('data.cart.notices', [
                'Harga Kabel Data berubah menjadi Rp90.000.',
                'Kode promo PROMOHILANG sudah tidak berlaku dan dilepas dari keranjangmu.',
            ]);

        // Told once: the next read has nothing new.
        $this->getJson('/api/v1/cart')->assertOk()->assertJsonPath('data.notices', []);

        $this->setPrice($product, 95000);
        $this->getJson('/api/v1/cart')->assertOk()->assertJsonPath('data.notices', ['Harga Kabel Data berubah menjadi Rp95.000.']);
    }

    public function test_a_running_promo_the_cart_no_longer_reaches_leaves_with_its_reason(): void
    {
        $this->coupon('MIN95')->update(['min_required' => DiscountRequirement::Price->value, 'min_required_value' => 95000]);
        $product = $this->stockedProduct(100000);
        $this->appCheckout($product, coupon: 'MIN95');

        $this->setPrice($product, 90000);

        $this->getJson('/api/v1/cart')->assertOk()->assertJsonPath('data.notices', [
            'Harga Kabel Data berubah menjadi Rp90.000.',
            'Kode promo MIN95 dilepas dari keranjangmu. Kupon ini berlaku untuk belanja minimal Rp95.000.',
        ]);
    }

    private function coupon(string $code, ?CarbonInterface $endsAt = null, int $limit = 10): Discount
    {
        return Discount::query()->create([
            'code' => $code, 'is_active' => true, 'type' => DiscountType::Percentage, 'value' => 10,
            'apply_to' => DiscountApplyTo::Order->value, 'min_required' => DiscountRequirement::None->value,
            'eligibility' => DiscountEligibility::Everyone->value, 'usage_limit' => $limit, 'total_use' => 0,
            'start_at' => now()->subDay(), 'end_at' => $endsAt ?? now()->addDay(),
        ]);
    }

    /** Staff stop delivering to the checkout's destination, courier and option untouched. */
    private function withdrawZone(string $withdrawal): void
    {
        $zone = Zone::query()->findOrFail($this->option->zone_id);

        match ($withdrawal) {
            'disabled' => $zone->update(['is_enabled' => false]),
            'country-removed' => $zone->countries()->detach(),
        };
    }

    private function webCheckout(Product $product): void
    {
        $this->actingAs(User::factory()->create())->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $product->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-address'), [...$this->address(), 'cart_id' => $this->shownCartId()])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $this->checkoutRevision(), 'service_code' => (string) $this->option->id])->assertSessionHasNoErrors();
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

    private function appCheckout(Product $product, ?string $coupon = null): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1])->assertOk();

        if ($coupon !== null) {
            $this->postJson('/api/v1/cart/coupon', ['code' => $coupon])->assertOk();
        }

        $this->postJson('/api/v1/checkout/shipping-address', $this->address())->assertOk();
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();
    }

    /** What the app shows as the order total: goods plus the picked courier. */
    private function appShownTotal(): int
    {
        $data = $this->getJson('/api/v1/checkout')->assertOk()->json('data');

        return (int) $data['cart']['totals']['total'] + (int) ($data['shipping_option']['amount'] ?? 0);
    }

    /**
     * @return array<string, string>
     */
    private function address(): array
    {
        return [
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
            'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153',
            'city' => 'Cirebon',
            'state' => 'Jawa Barat',
            'phone_number' => '081234567890',
        ];
    }

    private function stockedProduct(int $amount): Product
    {
        $product = Product::factory()->standard()->create([
            'published_at' => now()->subDay(),
            'name' => 'Kabel Data',
            'weight_value' => 0.5,
            'weight_unit' => 'kg',
        ]);
        $product->mutateStock($this->inventory->id, 10);

        Price::query()->create([
            'priceable_type' => $product->getMorphClass(),
            'priceable_id' => $product->id,
            'amount' => $amount,
            'currency_id' => $this->currency->id,
        ]);

        return $product;
    }

    private function deletePrice(Product $product): void
    {
        Price::query()
            ->where('priceable_type', $product->getMorphClass())
            ->where('priceable_id', $product->id)
            ->delete();
    }

    private function setPrice(Product $product, int $amount): void
    {
        Price::query()
            ->where('priceable_type', $product->getMorphClass())
            ->where('priceable_id', $product->id)
            ->update(['amount' => $amount]);
    }
}
