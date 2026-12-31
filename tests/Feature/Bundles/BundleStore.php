<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\Product\SaveBundle;
use App\Actions\Warehouse\OverrideAllocation;
use App\Models\OrderReturnRequest;
use App\Models\OrderShipment;
use App\Models\OrderShipmentLine;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;

/**
 * A store selling a phone case, a tempered glass and a bundle of both (a
 * variant of the "Set iPhone 17" listing, as staff link them), from two
 * warehouses: Cirebon (the default) and Bandung. Orders are placed through
 * the app's API with the store's own courier and a bank transfer.
 *
 * Laravel runs setUpBundleStore() before each test (setUpTraits()).
 */
trait BundleStore
{
    protected Currency $currency;

    protected Inventory $cirebon;

    protected Inventory $bandung;

    protected CarrierOption $courier;

    protected PaymentMethod $transfer;

    protected Product $listing;

    protected ProductVariant $case;

    protected ProductVariant $glass;

    protected ProductVariant $bundle;

    protected function setUpBundleStore(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $this->currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $country = Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $this->currency->id]);
        $zone->countries()->attach($country->id);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $this->courier = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $this->transfer = PaymentMethod::factory()->create(['title' => 'Transfer Bank', 'slug' => 'bank-transfer', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->paymentMethods()->attach($this->transfer->id);
        $this->cirebon = Inventory::factory()->create(['name' => 'Gudang Cirebon', 'is_default' => true, 'country_id' => $country->id]);
        $this->bandung = Inventory::factory()->create(['name' => 'Gudang Bandung', 'is_default' => false, 'country_id' => $country->id]);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $this->currency->id]);
        Cache::flush();

        $this->listing = Product::factory()->create([
            'name' => 'Set iPhone 17', 'slug' => 'set-iphone-17', 'type' => ProductType::Variant,
            'is_visible' => true, 'published_at' => now()->subDay(), 'weight_value' => 0.2, 'weight_unit' => 'kg',
        ]);
        $this->case = $this->variant('Case Clear', 'SET-19', 50000, 20000);
        $this->glass = $this->variant('Tempered Glass', 'SET-27', 30000, 10000);
        $this->bundle = $this->variant('Bundle Case + TG', 'SET-10', 70000, 30000);
    }

    protected function variant(string $name, string $sku, int $price, int $cost): ProductVariant
    {
        $variant = ProductVariant::query()->create([
            'product_id' => $this->listing->id, 'name' => $name, 'sku' => $sku, 'weight_value' => 0.1, 'weight_unit' => 'kg',
        ]);
        Price::query()->create([
            'priceable_type' => $variant->getMorphClass(), 'priceable_id' => $variant->id,
            'amount' => $price, 'cost_amount' => $cost, 'currency_id' => $this->currency->id,
        ]);

        return $variant;
    }

    /** The bundle takes one case and $glasses tempered glasses. */
    protected function linkBundle(int $glasses = 1): void
    {
        resolve(SaveBundle::class)->handle($this->bundle, [
            ['type' => 'variant', 'id' => $this->case->id, 'quantity' => 1],
            ['type' => 'variant', 'id' => $this->glass->id, 'quantity' => $glasses],
        ]);
    }

    /** Staff count the stock in. */
    protected function stockIn(ProductVariant|Product $sku, Inventory $warehouse, int $units): void
    {
        $sku->mutateStock($warehouse->id, $units);
    }

    /**
     * Each SKU's own ledger sum per warehouse: [Cirebon, Bandung].
     *
     * @return array{0: int, 1: int}
     */
    protected function own(ProductVariant|Product $sku): array
    {
        $sum = fn (Inventory $warehouse): int => (int) InventoryHistory::query()
            ->where('stockable_type', $sku->getMorphClass())
            ->where('stockable_id', $sku->getKey())
            ->where('inventory_id', $warehouse->id)
            ->sum('quantity');

        return [$sum($this->cirebon), $sum($this->bandung)];
    }

    protected function buyer(): User
    {
        $buyer = User::factory()->create();
        Sanctum::actingAs($buyer);

        return $buyer;
    }

    /**
     * Fills the signed-in buyer's cart and picks the courier: the plan is made here.
     *
     * @param  list<array{0: ProductVariant, 1: int}>  $lines
     */
    protected function checkoutOf(array $lines): void
    {
        foreach ($lines as [$variant, $quantity]) {
            $this->postJson('/api/v1/cart/items', ['product_id' => $this->listing->id, 'variant_id' => $variant->id, 'quantity' => $quantity])->assertOk();
        }

        $this->postJson('/api/v1/checkout/shipping-address', [
            'first_name' => 'Budi', 'last_name' => 'Santoso', 'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '45153', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081234567890',
        ])->assertOk();
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->courier->id])->assertOk();
    }

    protected function placeOrder(): TestResponse
    {
        return $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => $this->transfer->id]);
    }

    /**
     * @param  list<array{0: ProductVariant, 1: int}>  $lines
     */
    protected function ordered(array $lines): Order
    {
        $this->buyer();
        $this->checkoutOf($lines);
        $this->placeOrder()->assertCreated();

        return Order::query()->latest('id')->firstOrFail();
    }

    /** The order's parcels reached the buyer: the order is completed and paid. */
    protected function delivered(Order $order): Order
    {
        OrderShipment::query()->where('order_id', $order->id)->update(['status' => 'delivered']);
        Order::query()->whereKey($order->id)->update([
            'status' => OrderStatus::Completed->value,
            'payment_status' => PaymentStatus::Paid->value,
            'shipping_status' => ShippingStatus::Delivered->value,
        ]);

        return $order->refresh();
    }

    /**
     * @param  list<array{0: OrderItem, 1: int}>  $items
     */
    protected function approvedReturn(Order $order, array $items): OrderReturnRequest
    {
        return OrderReturnRequest::query()->create([
            'order_id' => $order->id,
            'user_id' => $order->customer_id,
            'status' => OrderReturnRequest::STATUS_APPROVED,
            'reason' => 'damaged',
            'items' => array_map(static fn (array $entry): array => ['order_item_id' => $entry[0]->id, 'qty' => $entry[1]], $items),
        ]);
    }

    /** The staff move, with the courier re-quoting each parcel it changes. */
    protected function staffMove(): OverrideAllocation
    {
        $this->app->instance(FetchDeliveryRates::class, new class
        {
            /** @return list<array<string, mixed>> */
            public function handle(): array
            {
                return [['carrier_code' => 'jne', 'carrier_name' => 'JNE', 'service_code' => 'REG', 'service_name' => 'REG', 'amount' => 15000, 'currency' => 'IDR']];
            }
        });

        return resolve(OverrideAllocation::class);
    }

    /**
     * Moves $qty units of the SKU's parcel line from Cirebon to Bandung.
     *
     * @return array<string, int>
     */
    protected function move(Order $order, int $variantId, int $qty): array
    {
        $line = OrderShipmentLine::query()
            ->whereIn('order_shipment_id', OrderShipment::query()->where('order_id', $order->id)->select('id'))
            ->where('purchasable_id', $variantId)
            ->sole();

        return [
            'shipment_line_id' => $line->id, 'purchasable_type' => $line->purchasable_type, 'purchasable_id' => $variantId,
            'qty' => $qty, 'from_inventory_id' => $this->cirebon->id, 'to_inventory_id' => $this->bandung->id,
        ];
    }
}
