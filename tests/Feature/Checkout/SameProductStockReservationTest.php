<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\DTO\AllocationPlan;
use App\DTO\ShipmentDraft;
use App\Models\Product;
use App\Models\User;
use App\Stock\AllocationPlanStockAllocator;
use App\Support\CheckoutAllocationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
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
use Shopper\Core\Stock\StockAllocation;
use Tests\TestCase;

/**
 * An order reserves each cart line's quantity once, also when two lines
 * hold the same product, and cancelling it gives back exactly what it
 * reserved.
 *
 * Before, Shopper reserved line by line and the plan's allocator returned
 * every planned unit of the product for each line: two lines of one
 * product (1 and 2 units) took 6 units from a stock of 20, not 3, and the
 * cancellation gave back only the 3 the shipments listed.
 */
final class SameProductStockReservationTest extends TestCase
{
    use RefreshDatabase;

    private CarrierOption $option;

    private PaymentMethod $payment;

    private Product $product;

    private Inventory $inventory;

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
        $this->inventory = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);
        Cache::flush();

        $this->product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'weight_value' => 0.5, 'weight_unit' => 'kg']);
        $this->product->mutateStock($this->inventory->id, 20);
        Price::query()->create(['priceable_type' => $this->product->getMorphClass(), 'priceable_id' => $this->product->id, 'amount' => 50000, 'currency_id' => $currency->id]);
    }

    public function test_two_lines_of_one_product_reserve_their_units_once_and_a_cancel_gives_them_back(): void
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

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->payment->id, 'expected_total' => 165000])->assertCreated();

        $order = Order::query()->sole();
        $this->assertSame(17, $this->stock(), 'Three units ordered, three reserved.');

        $this->postJson('/api/v1/orders/'.$order->number.'/cancel')->assertSuccessful();

        $this->assertSame(20, $this->stock(), 'The cancel gives back what the order reserved.');
    }

    public function test_each_reservation_takes_only_its_own_units_from_the_plan(): void
    {
        $second = Inventory::factory()->create(['is_default' => false]);
        $this->product->mutateStock($second->id, 20);
        $morph = $this->product->getMorphClass();
        $context = resolve(CheckoutAllocationContext::class);
        $context->set(new AllocationPlan([
            new ShipmentDraft($this->inventory->id, [['purchasable_type' => $morph, 'purchasable_id' => $this->product->id, 'qty' => 1]]),
            new ShipmentDraft($second->id, [['purchasable_type' => $morph, 'purchasable_id' => $this->product->id, 'qty' => 2]]),
        ]));
        $allocator = resolve(AllocationPlanStockAllocator::class);

        try {
            $first = $allocator->allocate($this->product, 1);
            $next = $allocator->allocate($this->product, 2);
        } finally {
            $context->clear();
        }

        $this->assertSame([[$this->inventory->id, 1]], $this->pairs($first), 'The 1-unit line takes the unit planned first.');
        $this->assertSame([[$second->id, 2]], $this->pairs($next), 'The 2-unit line takes the rest of the plan.');
    }

    private function stock(): int
    {
        return (int) $this->product->refresh()->stockInventory($this->inventory->id);
    }

    /**
     * @param  array<int, StockAllocation>  $allocations
     * @return list<array{0: int, 1: int}>
     */
    private function pairs(array $allocations): array
    {
        return array_map(static fn (StockAllocation $allocation): array => [$allocation->inventoryId, $allocation->quantity], array_values($allocations));
    }
}
