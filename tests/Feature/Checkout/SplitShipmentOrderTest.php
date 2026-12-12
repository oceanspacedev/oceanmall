<?php

declare(strict_types=1);

namespace Tests\Feature\Checkout;

use App\Actions\CreateOrder;
use App\CheckoutSession;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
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

        $user = User::factory()->create();
        $paymentMethod = PaymentMethod::factory()->create(['driver' => 'manual', 'is_enabled' => true]);
        $defaultInventory = Inventory::factory()->create(['is_default' => true]);
        $secondaryInventory = Inventory::factory()->create(['is_default' => false]);
        Zone::factory()->create(['is_enabled' => true])->countries()->attach($defaultInventory->country_id);
        $product = Product::factory()->standard()->create(['name' => 'Split Stock Product']);

        $product->mutateStock($defaultInventory->id, 2);
        $product->mutateStock($secondaryInventory->id, 3);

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

        $this->actingAs($user);
        session()->put(config('shopper.cart.session.key', 'shopper_cart'), $cart->id);
        session()->put(CheckoutSession::KEY, [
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
                $defaultInventory->id => [
                    'id' => 'jne:REG',
                    'driver' => 'rajaongkir',
                    'carrier_code' => 'jne',
                    'carrier_name' => 'Jalur Nugraha Ekakurir (JNE)',
                    'service_code' => 'REG',
                    'service_name' => 'Reguler',
                    'amount' => 12000,
                    'currency' => 'IDR',
                ],
                $secondaryInventory->id => [
                    'id' => 'jnt:EZ',
                    'carrier_code' => 'jnt',
                    'carrier_name' => 'J&T Express',
                    'service_code' => 'EZ',
                    'service_name' => 'Regular Service',
                    'amount' => 18000,
                    'currency' => 'IDR',
                ],
            ],
            'payment' => [[
                'id' => $paymentMethod->id,
                'driver' => 'manual',
                'title' => 'Manual',
            ]],
        ]);

        $order = resolve(CreateOrder::class)->handle();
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
        // The quoting driver is recorded on the shipment; a rate without one stays null.
        $this->assertSame('rajaongkir', $shipments[0]->driver);
        $this->assertNull($shipments[1]->driver);
        $this->assertSame('jne', $shipments[0]->carrier_code);
        $this->assertSame('JNE', $shipments[0]->carrier_name);
        $this->assertSame('REG', $shipments[0]->service_code);
        $this->assertSame('REGULER', $shipments[0]->service_name);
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
        $this->assertSame('EZ', $shipments[1]->service_code);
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
        Zone::factory()->create(['is_enabled' => true])->countries()->attach($defaultInventory->country_id);

        /** @var Product $product */
        $product = Product::factory()->standard()->create(['name' => 'Allocation Stock Product']);
        $product->mutateStock($defaultInventory->id, 3);
        $product->mutateStock($secondaryInventory->id, 2);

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
        session()->put(CheckoutSession::KEY, [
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
                $defaultInventory->id => [
                    'id' => 'jne:REG', 'carrier_code' => 'jne', 'service_code' => 'REG',
                    'service_name' => 'Reguler', 'amount' => 10000, 'currency' => 'IDR',
                ],
                $secondaryInventory->id => [
                    'id' => 'jnt:EZ', 'carrier_code' => 'jnt', 'service_code' => 'EZ',
                    'service_name' => 'Regular', 'amount' => 8000, 'currency' => 'IDR',
                ],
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

        resolve(CreateOrder::class)->handle();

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
