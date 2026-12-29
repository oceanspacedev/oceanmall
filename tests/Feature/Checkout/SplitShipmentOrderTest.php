<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\CreateOrder;
use App\Actions\Warehouse\SuggestAllocation;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\User;
use App\Shipping\SelectedRate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

final class SplitShipmentOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_order_persists_split_shipments_from_allocation_plan(): void
    {
        $this->requireModules('Komerce');

        $this->assertTrue(Schema::hasTable('order_shipments'));
        $this->assertTrue(Schema::hasTable('order_shipment_lines'));

        // RajaOngkir Cost quotes JNE REG and J&T EZ from both warehouses.
        config()->set('komerce.shipping_cost_api_key', 'test-komerce-key');
        config()->set('komerce.rajaongkir.cost_base_url', 'https://shipping.example.invalid');
        Http::fake(['https://shipping.example.invalid/api/v1/calculate/domestic-cost' => Http::response([
            'meta' => ['code' => 200, 'message' => 'Success'],
            'data' => [
                ['name' => 'Jalur Nugraha Ekakurir (JNE)', 'code' => 'jne', 'service' => 'REG', 'description' => 'Layanan Reguler', 'cost' => 12000, 'etd' => '2-3'],
                ['name' => 'J&T Express', 'code' => 'jnt', 'service' => 'EZ', 'description' => 'Regular Service', 'cost' => 18000, 'etd' => '3'],
            ],
        ])]);

        $user = User::factory()->create();
        $paymentMethod = PaymentMethod::factory()->create(['driver' => 'manual', 'is_enabled' => true]);
        $defaultInventory = Inventory::factory()->create(['is_default' => true, 'rajaongkir_origin_id' => '501']);
        $secondaryInventory = Inventory::factory()->create(['is_default' => false, 'rajaongkir_origin_id' => '114']);
        $zone = Zone::factory()->create(['is_enabled' => true]);
        $zone->countries()->attach($defaultInventory->country_id);

        foreach (['jne' => 'JNE Express', 'jnt' => 'J&T Express'] as $slug => $name) {
            $zone->carriers()->attach(Carrier::query()->create(['slug' => $slug, 'name' => $name, 'driver' => 'rajaongkir', 'is_enabled' => true])->id);
        }

        $product = Product::factory()->standard()->create(['name' => 'Split Stock Product']);

        $product->mutateStock($defaultInventory->id, 2);
        $product->mutateStock($secondaryInventory->id, 3);
        $product->prices()->create(['amount' => 100000, 'currency_id' => $this->sellInRupiah()->id]);

        $cart = Cart::query()->create([
            'currency_code' => 'IDR',
            'customer_id' => $user->id,
        ]);

        CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'quantity' => 4,
            'unit_price_amount' => 100000,
        ]);

        $address = [
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
            'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '10110',
            'city' => 'Jakarta',
            'country_id' => $defaultInventory->country_id,
            'phone_number' => '081234567890',
            'rajaongkir_destination_id' => '152',
        ];
        // The buyer picks JNE for the first package and J&T for the second
        // from what checkout quotes each of them.
        $quotes = resolve(FetchDeliveryRates::class)->forPlan(resolve(SuggestAllocation::class)->handle($cart, $address), $address, $cart);

        $this->actingAs($user);
        session()->put(config('shopper.cart.session.key', 'shopper_cart'), $cart->id);
        $checkout = $this->storeCheckout($cart, [
            'shipping_address' => $address,
            'shipping_option' => [[
                'id' => 'split-shipment',
                'name' => 'Split shipment',
                'price' => 0,
            ]],
            'shipping_options_by_shipment' => [
                $defaultInventory->id => SelectedRate::fromQuote(SelectedRate::pick($quotes[$defaultInventory->id], 'jne:REG')),
                $secondaryInventory->id => SelectedRate::fromQuote(SelectedRate::pick($quotes[$secondaryInventory->id], 'jnt:EZ')),
            ],
            'payment' => [[
                'id' => $paymentMethod->id,
                'driver' => 'manual',
                'title' => 'Manual',
            ]],
        ]);

        $order = resolve(CreateOrder::class)->handle($checkout, $cart);
        $metadata = json_decode((string) DB::table($order->getTable())->where('id', $order->id)->value('metadata'), true);

        $shipments = OrderShipment::query()
            ->with('lines')
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->get();

        $this->assertSame(430000, $order->refresh()->price_amount);
        $this->assertSame('152', data_get($metadata, 'shipping_address.destination_id'));
        $this->assertSame('rajaongkir', data_get($metadata, 'shipping_address.destination_driver'));
        $this->assertArrayNotHasKey('rajaongkir_destination_id', (array) data_get($metadata, 'shipping_address'));
        $this->assertSame($defaultInventory->country_id, data_get($metadata, 'shipping_address.country_id'));
        $this->assertCount(2, $shipments);

        $this->assertSame($defaultInventory->id, $shipments[0]->inventory_id);
        // The quoting driver is recorded on the shipment.
        $this->assertSame('rajaongkir', $shipments[0]->driver);
        $this->assertSame('rajaongkir', $shipments[1]->driver);
        // The buyer reads the courier as at checkout, not the provider's "JNT".
        $this->assertSame('J&T Express', $shipments[1]->carrier_name);
        $this->assertSame('jne', $shipments[0]->carrier_code);
        $this->assertSame('JNE Express', $shipments[0]->carrier_name);
        $this->assertSame('jne:REG', $shipments[0]->service_code);
        $this->assertSame('REG', $shipments[0]->service_name);
        $this->assertSame(12000, $shipments[0]->cost);
        $this->assertSame('pending', $shipments[0]->status);
        $this->assertSame([
            [
                'purchasable_type' => $product->getMorphClass(),
                'purchasable_id' => $product->id,
                'qty' => 2,
            ],
        ], $shipments[0]->lines->map->only(['purchasable_type', 'purchasable_id', 'qty'])->all());

        $this->assertSame($secondaryInventory->id, $shipments[1]->inventory_id);
        $this->assertSame('jnt', $shipments[1]->carrier_code);
        $this->assertSame('jnt:EZ', $shipments[1]->service_code);
        $this->assertSame(18000, $shipments[1]->cost);
        $this->assertSame([
            [
                'purchasable_type' => $product->getMorphClass(),
                'purchasable_id' => $product->id,
                'qty' => 2,
            ],
        ], $shipments[1]->lines->map->only(['purchasable_type', 'purchasable_id', 'qty'])->all());
    }

    /**
     * Critical 1: Stock reservation must follow the AllocationPlan — each inventory should show
     * a decrease matching its allocated qty, not just the default inventory.
     */
    public function test_create_order_decreases_stock_per_allocation_plan_inventories(): void
    {
        $user = User::factory()->create();
        $paymentMethod = PaymentMethod::factory()->create(['driver' => 'manual', 'is_enabled' => true]);
        $defaultInventory = Inventory::factory()->create(['is_default' => true]);
        $secondaryInventory = Inventory::factory()->create(['is_default' => false]);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $this->sellInRupiah()->id]);
        $zone->countries()->attach($defaultInventory->country_id);
        $delivery = $this->pickedStoreOption($zone, $defaultInventory->country_id, 10000);

        /** @var Product $product */
        $product = Product::factory()->standard()->create(['name' => 'Allocation Stock Product']);
        $product->mutateStock($defaultInventory->id, 3);
        $product->mutateStock($secondaryInventory->id, 2);
        $product->prices()->create(['amount' => 50000, 'currency_id' => $zone->currency_id]);

        $cart = Cart::query()->create([
            'currency_code' => 'IDR',
            'customer_id' => $user->id,
        ]);

        CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'quantity' => 5,
            'unit_price_amount' => 50000,
        ]);

        $this->actingAs($user);
        session()->put(config('shopper.cart.session.key', 'shopper_cart'), $cart->id);
        $checkout = $this->storeCheckout($cart, [
            'shipping_address' => [
                'first_name' => 'Budi',
                'last_name' => 'Santoso',
                'street_address' => 'Jl. Merdeka 1',
                'postal_code' => '10110',
                'city' => 'Jakarta',
                'country_id' => $defaultInventory->country_id,
                'phone_number' => '081234567890',
                'rajaongkir_destination_id' => '152',
            ],
            'shipping_option' => [[
                'id' => 'split-shipment',
                'name' => 'Split shipment',
                'price' => 0,
            ]],
            'shipping_options_by_shipment' => [
                $defaultInventory->id => $delivery,
                $secondaryInventory->id => $delivery,
            ],
            'allocation_plan' => [
                'shipments' => [
                    [
                        'inventory_id' => $defaultInventory->id,
                        'lines' => [
                            ['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 3],
                        ],
                    ],
                    [
                        'inventory_id' => $secondaryInventory->id,
                        'lines' => [
                            ['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 2],
                        ],
                    ],
                ],
            ],
            'payment' => [[
                'id' => $paymentMethod->id,
                'driver' => 'manual',
                'title' => 'Manual',
            ]],
        ]);

        resolve(CreateOrder::class)->handle($checkout, $cart);

        // Each inventory must show a decrease matching its plan qty
        $this->assertSame(0, $product->stockInventory($defaultInventory->id), 'Default inventory stock should be 0 after reserving 3 from 3');
        $this->assertSame(0, $product->stockInventory($secondaryInventory->id), 'Secondary inventory stock should be 0 after reserving 2 from 2');

        // InventoryHistory must record reservation events for both inventories
        $defaultHistory = InventoryHistory::query()
            ->where('stockable_type', $product->getMorphClass())
            ->where('stockable_id', $product->id)
            ->where('inventory_id', $defaultInventory->id)
            ->where('quantity', -3)
            ->exists();

        $secondaryHistory = InventoryHistory::query()
            ->where('stockable_type', $product->getMorphClass())
            ->where('stockable_id', $product->id)
            ->where('inventory_id', $secondaryInventory->id)
            ->where('quantity', -2)
            ->exists();

        $this->assertTrue($defaultHistory, 'InventoryHistory must record -3 for default inventory');
        $this->assertTrue($secondaryHistory, 'InventoryHistory must record -2 for secondary inventory');
    }
}
