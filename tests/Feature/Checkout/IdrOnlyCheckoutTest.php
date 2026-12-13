<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Checkout\SelectedShipmentRates;
use App\Actions\CreateOrder;
use App\Actions\Warehouse\SuggestAllocation;
use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use App\Shipping\SelectedRate;
use App\Support\CheckoutCurrency;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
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
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * OceanMall checks out in rupiah only (owner decision, AGENTS.md): the
 * payment rails (Komerce VA / QRIS), the couriers and the PPN rules are
 * IDR-only. A cart in another currency (filled while browsing another zone)
 * is offered no courier and no payment method, and prepare-payment, place
 * order (web and app) and CreateOrder refuse it. Browsing and filling it
 * stay possible.
 *
 * Before, a US$6.99 cart with a US$1.00 store courier placed a USD 7.99
 * order whose QRIS / VA payment is created and settled in rupiah.
 */
final class IdrOnlyCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const string IDR_ONLY = 'Checkout hanya tersedia dalam mata uang IDR. Ganti wilayah belanja ke negara yang memakai IDR untuk melanjutkan.';

    private Product $product;

    private PaymentMethod $payment;

    private CarrierOption $dollarOption;

    private Country $unitedStates;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();

        $manifest = public_path('build/manifest.json');
        $this->withHeader('X-Inertia-Version', file_exists($manifest) ? hash_file('xxh128', $manifest) : '');

        $idr = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $usd = Currency::query()->where('code', 'USD')->first()
            ?? Currency::factory()->create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'format' => '$1,234.56']);
        $indonesia = Country::factory()->create(['cca2' => 'ID']);
        $this->unitedStates = Country::factory()->create(['cca2' => 'US']);
        $rupiahZone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $idr->id]);
        $rupiahZone->countries()->attach($indonesia->id);
        $dollarZone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $usd->id]);
        $dollarZone->countries()->attach($this->unitedStates->id);

        // A store courier priced in dollars in the dollar zone: the freight
        // currency matches the cart's, only the checkout currency does not.
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $rupiahZone->carriers()->attach($carrier->id);
        $dollarZone->carriers()->attach($carrier->id);
        CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $rupiahZone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $this->dollarOption = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $dollarZone->id, 'name' => 'Standard', 'price' => 100, 'is_enabled' => true]);

        $this->payment = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);
        $rupiahZone->paymentMethods()->attach($this->payment->id);
        $dollarZone->paymentMethods()->attach($this->payment->id);

        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $indonesia->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $idr->id]);
        Cache::flush();

        $this->product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->product->mutateStock($inventory->id, 20);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $idr->id]);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 699, 'currency_id' => $usd->id]);
    }

    public function test_the_web_checkout_offers_no_courier_and_no_payment_method_for_a_dollar_cart(): void
    {
        [$buyer, $cart] = $this->dollarCartFilledOnTheWeb();
        $this->post(route('shop.checkout.shipping-address'), [...$this->address(), 'cart_id' => $cart->id])->assertSessionHasNoErrors();

        $this->actingAs($buyer)
            ->get(route('shop.checkout.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('cart.currency_code', 'USD')
                ->where('deliveryOptions', [])
                ->where('paymentOptions', [])
                ->where('shippingRatesHint', self::IDR_ONLY));

        // The dollar courier cannot be picked either.
        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => CartCheckout::of($cart)->version(), 'service_code' => (string) $this->dollarOption->id])
            ->assertSessionHasErrors(['service_code' => self::IDR_ONLY]);
        $this->assertNull(CartCheckout::of($cart)->shipping_option);
    }

    public function test_a_web_order_of_a_dollar_cart_is_refused(): void
    {
        [, $cart] = $this->dollarCartFilledOnTheWeb();
        $this->storeDollarPick($cart);

        $this->post(route('shop.checkout.place-order'), [
            'payment_method_id' => $this->payment->id,
            'checkout_revision' => CartCheckout::of($cart)->version(),
            'expected_total' => 699 + 100,
        ])->assertSessionHasErrors(['order' => self::IDR_ONLY]);

        $this->assertSame(0, Order::query()->count(), 'No USD order paid through rupiah rails.');
        $this->assertNull($cart->refresh()->completed_at);
    }

    public function test_web_prepare_payment_of_a_dollar_cart_is_refused(): void
    {
        [, $cart] = $this->dollarCartFilledOnTheWeb();
        $this->storeDollarPick($cart);

        $this->post(route('shop.checkout.prepare-payment'), ['payment_method_id' => $this->payment->id, 'cart_id' => $cart->id])
            ->assertSessionHasErrors(['payment' => self::IDR_ONLY]);

        $this->assertNull(session('checkout.payment'), 'No method is remembered for it.');
    }

    public function test_an_app_order_of_a_dollar_cart_is_refused(): void
    {
        [$buyer, $cart] = $this->dollarCartFilledOnTheWeb();
        $this->storeDollarPick($cart);
        Sanctum::actingAs($buyer);

        $this->postJson('/api/v1/checkout/place-order', [
            'payment_method_id' => $this->payment->id,
            'checkout_revision' => CartCheckout::of($cart)->version(),
            'expected_total' => 699 + 100,
        ])->assertStatus(422)->assertJsonPath('message', self::IDR_ONLY);

        $this->assertSame(0, Order::query()->count());
    }

    public function test_the_app_checkout_lists_no_courier_and_no_payment_method_for_a_dollar_cart(): void
    {
        [$buyer, $cart] = $this->dollarCartFilledOnTheWeb();
        $this->storeDollarPick($cart);
        Sanctum::actingAs($buyer);

        $this->getJson('/api/v1/checkout')
            ->assertOk()
            ->assertJsonPath('data.cart.currency', 'USD')
            ->assertJsonPath('data.shipping_rates', [])
            ->assertJsonPath('data.payment_methods', [])
            ->assertJsonPath('data.shipping_option', null)
            ->assertJsonPath('data.shipping_rates_hint', self::IDR_ONLY);
    }

    public function test_create_order_refuses_a_dollar_cart(): void
    {
        [, $cart] = $this->dollarCartFilledOnTheWeb();
        $this->storeDollarPick($cart);
        $checkout = [...CartCheckout::of($cart)->checkout(), 'payment' => [['id' => $this->payment->id, 'driver' => 'manual', 'slug' => 'bank-transfer']]];

        try {
            resolve(CreateOrder::class)->handle($checkout, $cart->refresh(), 699 + 100);
            $this->fail('A dollar cart was ordered.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertSame(self::IDR_ONLY, $e->getMessage());
        }

        $this->assertSame(0, Order::query()->count());
    }

    public function test_the_checkout_currency_is_a_store_setting(): void
    {
        $this->assertSame('IDR', CheckoutCurrency::code());
        $this->assertTrue(CheckoutCurrency::accepts('idr'));
        $this->assertFalse(CheckoutCurrency::accepts('USD'));

        config()->set('shopper.cart.checkout_currency', 'usd');
        $this->assertTrue(CheckoutCurrency::accepts('USD'));
        $this->assertFalse(CheckoutCurrency::accepts('IDR'));
    }

    /**
     * A signed-in browser in the United States zone adds a product: the cart
     * is a dollar cart.
     *
     * @return array{0: User, 1: Cart}
     */
    private function dollarCartFilledOnTheWeb(): array
    {
        $buyer = User::factory()->create();
        $this->actingAs($buyer)->withSession(['zone_country_code' => 'US']);
        $this->post(route('shop.cart.add'), ['product_id' => $this->product->id, 'quantity' => 1])->assertSessionHasNoErrors();
        $cart = Cart::query()->sole();
        $this->assertSame(['USD', 699], [$cart->currency_code, (int) $cart->lines()->sole()->unit_price_amount]);

        return [$buyer, $cart];
    }

    /**
     * The dollar courier stored as picked for a US address of the dollar
     * cart, as checkout stored it before carts were checked out in rupiah
     * only.
     */
    private function storeDollarPick(Cart $cart): void
    {
        $address = [...$this->address(), 'country_id' => $this->unitedStates->id];
        CartCheckout::saveAddress($cart, $address);
        $plan = resolve(SuggestAllocation::class)->handle($cart, $address);
        $row = [
            'service_code' => $this->dollarOption->id, 'service_name' => 'Standard', 'amount' => 100, 'currency' => 'USD',
            'carrier_code' => 'manual', 'carrier_name' => 'Kurir Toko', 'driver' => 'manual',
            'carrier_id' => $this->dollarOption->carrier_id,
        ];
        $pick = resolve(SelectedShipmentRates::class)->stamp(SelectedRate::fromQuote($row), $plan->shipments[0]);

        $this->assertTrue(CartCheckout::of($cart)->pickDelivery([$pick], [], $plan));
    }

    /**
     * @return array<string, string>
     */
    private function address(): array
    {
        return [
            'first_name' => 'John', 'last_name' => 'Doe', 'street_address' => '1 Main St',
            'postal_code' => '10001', 'city' => 'New York', 'state' => 'NY', 'phone_number' => '081234567890',
        ];
    }
}
