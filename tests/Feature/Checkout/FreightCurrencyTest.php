<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\Checkout\SelectedShipmentRates;
use App\Actions\Warehouse\SuggestAllocation;
use App\DTO\AllocationPlan;
use App\Models\CartCheckout;
use App\Models\Product;
use App\Models\User;
use App\Shipping\PickedRateStatus;
use App\Shipping\SelectedRate;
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
use Tests\TestCase;

/**
 * A delivery rate is offered, picked and charged only in the cart's
 * currency: amounts of two currencies are never added. A store sells in one
 * zone (Indonesia, IDR) unless staff add others; then a cart filled in one
 * zone can be checked out to an address of another, and its couriers are
 * priced in that other zone's currency.
 *
 * Before, a US$6.99 cart (filled on the web in the United States zone) was
 * checked out in the app to an Indonesian address with a Rp15.000 store
 * courier: the integers were added and the order was written as USD 156.99,
 * with an IDR shipment.
 */
final class FreightCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private const string REFUSAL = 'Opsi pengiriman tidak tersedia untuk mata uang keranjang ini.';

    private Product $product;

    private PaymentMethod $payment;

    private CarrierOption $rupiahOption;

    private Country $indonesia;

    private Zone $dollarZone;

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
        $this->indonesia = Country::factory()->create(['cca2' => 'ID']);
        $rupiahZone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $idr->id]);
        $rupiahZone->countries()->attach($this->indonesia->id);
        $this->dollarZone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $usd->id]);
        $this->dollarZone->countries()->attach(Country::factory()->create(['cca2' => 'US'])->id);

        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $rupiahZone->carriers()->attach($carrier->id);
        $this->rupiahOption = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $rupiahZone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);

        $this->payment = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);
        $rupiahZone->paymentMethods()->attach($this->payment->id);
        $this->dollarZone->paymentMethods()->attach($this->payment->id);

        $inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $this->indonesia->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $idr->id]);
        Cache::flush();

        $this->product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->product->mutateStock($inventory->id, 20);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $idr->id]);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 699, 'currency_id' => $usd->id]);
    }

    public function test_the_app_offers_no_rupiah_courier_for_a_dollar_cart(): void
    {
        [$buyer, $cart] = $this->dollarCartFilledOnTheWeb();
        Sanctum::actingAs($buyer);

        $data = $this->postJson('/api/v1/checkout/shipping-address', $this->address())->assertOk()->json('data');

        $this->assertSame('USD', $data['cart']['currency']);
        $this->assertSame([], $data['shipping_rates'], 'No rupiah courier is offered for a dollar cart.');

        // Picking it anyway (an app that still lists it) stores nothing.
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->rupiahOption->id, 'checkout_revision' => $data['checkout_revision']])
            ->assertStatus(422);
        $this->assertNull(CartCheckout::of($cart)->shipping_option);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_the_web_checkout_offers_no_rupiah_courier_for_a_dollar_cart_and_drops_one_picked(): void
    {
        [$buyer, $cart] = $this->dollarCartFilledOnTheWeb();
        $this->storeRupiahPick($cart);

        $this->actingAs($buyer)
            ->get(route('shop.checkout.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('cart.currency_code', 'USD')
                ->where('deliveryOptions', [])
                ->where('selectedDeliveryOption', null)
                ->where('confirmation', null));

        $this->assertNull(CartCheckout::of($cart)->shipping_option, 'The rupiah pick is dropped from the dollar cart.');
    }

    public function test_an_app_order_is_never_charged_freight_in_another_currency(): void
    {
        [$buyer, $cart] = $this->dollarCartFilledOnTheWeb();
        $this->storeRupiahPick($cart);
        Sanctum::actingAs($buyer);

        $this->postJson('/api/v1/checkout/place-order', [
            'payment_method_id' => $this->payment->id,
            'checkout_revision' => CartCheckout::of($cart)->version(),
            'expected_total' => 699 + 15000,
        ])->assertStatus(422)->assertJsonPath('message', __(self::REFUSAL));

        $this->assertSame(0, Order::query()->count(), 'No USD 156.99 order.');
        $this->assertNull($cart->refresh()->completed_at);
    }

    public function test_a_web_order_is_never_charged_freight_in_another_currency(): void
    {
        [$buyer, $cart] = $this->dollarCartFilledOnTheWeb();
        $this->storeRupiahPick($cart);
        $this->actingAs($buyer);

        $this->post(route('shop.checkout.place-order'), [
            'payment_method_id' => $this->payment->id,
            'checkout_revision' => CartCheckout::of($cart)->version(),
            'expected_total' => 699 + 15000,
        ])->assertSessionHasErrors(['order' => __(self::REFUSAL)]);

        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_rate_in_another_currency_is_never_offered_now(): void
    {
        $plan = $this->planFor(Cart::query()->create(['currency_code' => 'USD', 'zone_id' => $this->dollarZone->id]));
        $checkout = ['shipping_address' => ['country_id' => $this->indonesia->id], 'shipping_option' => [$this->rupiahPick($plan)]];
        // Quoted as picked: only its currency differs from the cart's.
        $quotes = [$plan->shipments[0]->inventory_id => [$this->rupiahRow()]];

        $this->assertSame(PickedRateStatus::OtherCurrency, resolve(SelectedShipmentRates::class)->offeredNow($plan, $checkout, $quotes, 'USD'));
        $this->assertSame(PickedRateStatus::Offered, resolve(SelectedShipmentRates::class)->offeredNow($plan, $checkout, $quotes, 'IDR'));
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
     * The rupiah courier stored as picked for the dollar cart's Indonesian
     * address, as the app stored it before rates were offered by currency.
     */
    private function storeRupiahPick(Cart $cart): void
    {
        $address = [...$this->address(), 'country_id' => $this->indonesia->id];
        CartCheckout::saveAddress($cart, $address);
        $plan = $this->planFor($cart, $address);

        $this->assertTrue(CartCheckout::of($cart)->pickDelivery([$this->rupiahPick($plan)], [], $plan));
    }

    /**
     * @param  array<string, mixed>|null  $address
     */
    private function planFor(Cart $cart, ?array $address = null): AllocationPlan
    {
        if ($cart->lines()->doesntExist()) {
            $cart->lines()->create(['purchasable_type' => $this->product->getMorphClass(), 'purchasable_id' => $this->product->id, 'quantity' => 1, 'unit_price_amount' => 699]);
        }

        return resolve(SuggestAllocation::class)->handle($cart, $address ?? [...$this->address(), 'country_id' => $this->indonesia->id]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rupiahPick(AllocationPlan $plan): array
    {
        return resolve(SelectedShipmentRates::class)->stamp(SelectedRate::fromQuote($this->rupiahRow()), $plan->shipments[0]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rupiahRow(): array
    {
        $row = SelectedRate::pick(resolve(FetchDeliveryRates::class)->handle(['country_id' => $this->indonesia->id], []), $this->rupiahOption->id);
        $this->assertIsArray($row);
        $this->assertSame('IDR', $row['currency']);

        return $row;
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
