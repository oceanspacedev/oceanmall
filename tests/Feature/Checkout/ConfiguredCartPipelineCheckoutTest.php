<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use App\Models\User;
use App\Support\CartPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Pipelines\ApplyDiscounts;
use Shopper\Cart\Pipelines\Calculate;
use Shopper\Cart\Pipelines\CalculateLines;
use Shopper\Cart\Pipelines\CalculateTax;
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
use Shopper\Core\Models\OrderTaxLine;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\TaxRate;
use Shopper\Core\Models\TaxZone;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * config/shopper/cart.php lets a store remove the tax step of the cart
 * pipeline that prices an order, or run it before the coupon. Checkout
 * prices the cart with the same steps in the same order
 * (CartPricing::quote()), so the total the buyer is shown is the total the
 * order charges, and the order is placed. Every tax record of the order says
 * what that pricing charged: the order's tax, each item's tax and its tax
 * lines, and whether the PPN sat inside the prices (checkout_totals, which
 * the order page, the API and the mails label from). A pipeline that totals
 * before it taxes charges no PPN it then records, so it is refused.
 *
 * Before, the quote always ran Shopper's default steps: with the tax step
 * removed, checkout showed Rp70.500 for a Rp50.000 item and Rp15.000 freight,
 * Shopper charged Rp65.000, and place order refused (422) on every reload.
 * Then Shopper's CreateOrderTaxLinesAction taxed each item again by the
 * country's zone before the coupon: a tax-free order's item carried Rp5.500
 * PPN, and a LAMA10 order's item Rp5.500 against the Rp4.950 charged.
 *
 * One product at Rp50.000, PPN 11% (on top unless the row says included),
 * Rp15.000 store delivery.
 */
final class ConfiguredCartPipelineCheckoutTest extends TestCase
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

        Discount::query()->create([
            'code' => 'LAMA10', 'is_active' => true, 'type' => DiscountType::Percentage, 'value' => 10,
            'apply_to' => DiscountApplyTo::Order->value, 'min_required' => DiscountRequirement::None->value,
            'eligibility' => DiscountEligibility::Everyone->value, 'usage_limit' => null, 'total_use' => 0,
            'start_at' => now()->subDay(), 'end_at' => now()->addDay(),
        ]);
    }

    /**
     * @return iterable<string, array{0: list<class-string>, 1: string|null, 2: bool, 3: int, 4: int}>
     */
    public static function pipelines(): iterable
    {
        $default = [CalculateLines::class, ApplyDiscounts::class, CalculateTax::class, Calculate::class];
        $untaxed = [CalculateLines::class, ApplyDiscounts::class, Calculate::class];
        $taxFirst = [CalculateLines::class, CalculateTax::class, ApplyDiscounts::class, Calculate::class];

        // pipeline, coupon, PPN included in the prices, total shown and charged, PPN recorded
        yield 'default, no coupon' => [$default, null, false, 70500, 5500];
        yield 'default, LAMA10' => [$default, 'LAMA10', false, 64950, 4950];
        yield 'default, LAMA10, PPN included' => [$default, 'LAMA10', true, 60000, 4459];
        yield 'tax step removed, no coupon' => [$untaxed, null, false, 65000, 0];
        yield 'tax step removed, LAMA10' => [$untaxed, 'LAMA10', false, 60000, 0];
        yield 'tax before the coupon, no coupon' => [$taxFirst, null, false, 70500, 5500];
        yield 'tax before the coupon, LAMA10' => [$taxFirst, 'LAMA10', false, 64950, 4950];
        yield 'tax before the coupon, LAMA10, PPN included' => [$taxFirst, 'LAMA10', true, 60000, 4459];
    }

    public function test_a_pipeline_that_totals_before_it_taxes_is_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertOk();
        config(['shopper.cart.pipelines.cart' => [CalculateLines::class, ApplyDiscounts::class, Calculate::class, CalculateTax::class]]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ends with '.Calculate::class);

        resolve(CartPricing::class)->quote(Cart::query()->sole());
    }

    /**
     * @param  list<class-string>  $pipeline
     */
    #[DataProvider('pipelines')]
    public function test_the_app_checkout_shows_the_total_the_order_charges(array $pipeline, ?string $coupon, bool $inclusive, int $total, int $tax): void
    {
        config(['shopper.cart.pipelines.cart' => $pipeline]);
        TaxZone::query()->update(['is_tax_inclusive' => $inclusive]);
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])->assertOk();

        if ($coupon !== null) {
            $this->postJson('/api/v1/cart/coupon', ['code' => $coupon])->assertOk();
        }

        $this->postJson('/api/v1/checkout/shipping-address', $this->address())->assertOk();
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();

        $data = $this->getJson('/api/v1/checkout')->assertOk()->json('data');
        $shown = (int) $data['cart']['totals']['total'] + (int) $data['shipping_option']['amount'];
        $this->assertSame($total, $shown);

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => $shown])
            ->assertCreated()
            ->assertJsonPath('data.amount', $shown);

        $order = Order::query()->sole();
        $this->assertSame($shown, (int) $order->price_amount);
        $this->assertSame($coupon, $order->discount_code);
        $this->assertTaxRecords($order, $tax, $inclusive);

        $this->getJson('/api/v1/orders/'.$order->number)
            ->assertOk()
            ->assertJsonPath('data.breakdown.tax', $tax)
            ->assertJsonPath('data.breakdown.tax_inclusive', $inclusive);
    }

    /**
     * @param  list<class-string>  $pipeline
     */
    #[DataProvider('pipelines')]
    public function test_the_web_checkout_shows_the_total_the_order_charges(array $pipeline, ?string $coupon, bool $inclusive, int $total, int $tax): void
    {
        config(['shopper.cart.pipelines.cart' => $pipeline]);
        TaxZone::query()->update(['is_tax_inclusive' => $inclusive]);
        $this->actingAs(User::factory()->create())->withSession(['zone_country_code' => 'ID']);
        $this->post(route('shop.cart.add'), ['product_id' => $this->product->id, 'quantity' => 1])->assertSessionHasNoErrors();

        if ($coupon !== null) {
            $this->post(route('shop.cart.coupon.store'), ['cart_id' => $this->shownCartId(), 'code' => $coupon])->assertSessionHasNoErrors();
        }

        $this->post(route('shop.checkout.shipping-address'), [...$this->address(), 'cart_id' => $this->shownCartId()])->assertSessionHasNoErrors();
        $this->post(route('shop.checkout.shipping-option'), ['checkout_revision' => $this->checkoutRevision(), 'service_code' => (string) $this->option->id])->assertSessionHasNoErrors();

        $shown = null;
        $this->get(route('shop.checkout.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$shown): void {
                $props = $page->toArray()['props'];
                $delivery = collect($props['deliveryOptions'])
                    ->first(fn (array $option): bool => (string) $option['service_code'] === (string) $props['selectedDeliveryOption']);
                $shown = (int) $props['cartContext']['total'] + (int) ($delivery['amount'] ?? 0);
            });
        $this->assertSame($total, $shown);

        $this->post(route('shop.checkout.place-order'), ['checkout_revision' => $this->checkoutRevision(), 'payment_method_id' => $this->payment->id, 'expected_total' => $shown])
            ->assertSessionHasNoErrors();

        $order = Order::query()->sole();
        $this->assertSame($shown, (int) $order->price_amount);
        $this->assertTaxRecords($order, $tax, $inclusive);
    }

    /**
     * The order, its item and the item's tax lines record the PPN checkout
     * charged, and checkout_totals whether it sat inside the prices.
     */
    private function assertTaxRecords(Order $order, int $tax, bool $inclusive): void
    {
        $item = $order->items()->sole();

        $this->assertSame($tax, (int) $order->tax_amount, 'The order records the PPN charged.');
        $this->assertSame($tax, (int) $item->tax_amount, 'The item records the PPN charged.');
        $this->assertSame($tax, (int) OrderTaxLine::query()->where('taxable_type', $item->getMorphClass())->where('taxable_id', $item->id)->sum('amount'), 'The item\'s tax lines add up to the PPN charged.');
        $this->assertSame($tax === 0 ? 0 : 1, OrderTaxLine::query()->count(), 'One PPN line when PPN was charged, none otherwise.');
        $this->assertSame($inclusive, json_decode((string) $order->getRawOriginal('metadata'), true)['checkout_totals']['tax_inclusive'] ?? null);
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
