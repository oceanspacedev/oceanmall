<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\OrderTaxLine;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\TaxRate;
use Shopper\Core\Models\TaxZone;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

/**
 * Each order item records the tax of the cart line it was written from,
 * also when two lines hold the same product, and an order whose item tax or
 * tax lines do not add up to the tax it charges is refused (CreateOrder).
 *
 * Before, the item tax was looked up by product: a cart with the same
 * Rp50.000 product on two lines (1 and 2 units, PPN 11% on top) charged
 * Rp16.500 PPN, while both items recorded Rp11.000, the last line's, and
 * their tax lines added up to Rp22.000.
 */
final class SameProductLinesTaxTest extends TestCase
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
    }

    public function test_each_item_records_the_tax_of_its_own_line(): void
    {
        $shown = $this->checkoutWithTwoLinesOfOneProduct();

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => $shown])
            ->assertCreated()
            ->assertJsonPath('data.amount', 181500);

        $order = Order::query()->sole();
        $this->assertSame(16500, (int) $order->tax_amount);
        $this->assertSame([[1, 5500, 5500], [2, 11000, 11000]], $order->items()->orderBy('quantity')->get()
            ->map(fn (OrderItem $item): array => [(int) $item->quantity, (int) $item->tax_amount, (int) $this->taxLinesOf($item)->sum('amount')])
            ->all(), 'Each item records the PPN of its own line.');
        $this->assertSame(16500, (int) OrderTaxLine::query()->sum('amount'), 'The tax lines add up to the PPN charged.');
    }

    public function test_an_item_no_cart_line_priced_refuses_the_order(): void
    {
        $shown = $this->checkoutWithTwoLinesOfOneProduct();

        // Shopper writes an item the checkout pricing never priced.
        Event::listen('eloquent.creating: '.OrderItem::class, static function (OrderItem $item): void {
            $item->unit_price_amount = (int) $item->unit_price_amount + 1;
        });

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => $shown])
            ->assertStatus(422);

        $this->assertSame(0, Order::query()->count(), 'No order is committed with tax records that disagree.');
        $this->assertSame(0, OrderTaxLine::query()->count());
        $this->assertNull(Cart::query()->sole()->completed_at, 'The cart stays open.');
    }

    /**
     * A customer cart holding the product on two lines (1 and 2 units), its
     * address saved and the delivery picked through the app. Returns the
     * total the app's checkout shows.
     */
    private function checkoutWithTwoLinesOfOneProduct(): int
    {
        $buyer = User::factory()->create();
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $buyer->id, 'zone_id' => Zone::query()->value('id')]);

        foreach ([1, 2] as $quantity) {
            $cart->lines()->create(['purchasable_type' => $this->product->getMorphClass(), 'purchasable_id' => $this->product->id, 'quantity' => $quantity, 'unit_price_amount' => 50000]);
        }

        Sanctum::actingAs($buyer);
        $this->postJson('/api/v1/checkout/shipping-address', [
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
        ])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->option->id])->assertOk();

        $data = $this->getJson('/api/v1/checkout')->assertOk()->json('data');
        $shown = (int) $data['cart']['totals']['total'] + (int) $data['shipping_option']['amount'];
        $this->assertSame(181500, $shown, 'Rp150.000 of goods, Rp16.500 PPN, Rp15.000 freight.');

        return $shown;
    }

    /**
     * @return Collection<int, OrderTaxLine>
     */
    private function taxLinesOf(OrderItem $item): Collection
    {
        return OrderTaxLine::query()->where('taxable_type', $item->getMorphClass())->where('taxable_id', $item->id)->get();
    }
}
