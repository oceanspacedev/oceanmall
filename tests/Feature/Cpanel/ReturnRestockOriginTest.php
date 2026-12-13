<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Actions\Cpanel\ProcessReturnRequest;
use App\Livewire\Shopper\OrderFinanceOpsPanel;
use App\Models\OrderReturnRequest;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A return restocked without a receiving warehouse goes back to the
 * warehouses its order's parcels shipped it from. When those cannot tell
 * which warehouse a returned unit came from (part of a product shipped from
 * two warehouses), staff choose the receiving warehouse; nothing is
 * credited until they do.
 *
 * Before, every returned unit was credited to the first warehouse whose
 * parcel held the product: two lines of one variant reserved one unit at A
 * and two at B came back as three units at A.
 */
final class ReturnRestockOriginTest extends TestCase
{
    use RefreshDatabase;

    private Inventory $first;

    private Inventory $second;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->first = Inventory::factory()->create(['is_default' => true]);
        $this->second = Inventory::factory()->create(['is_default' => false, 'country_id' => $this->first->country_id]);
        $product = Product::factory()->variant()->create(['is_visible' => true, 'published_at' => now()->subDay()]);
        $this->variant = ProductVariant::factory()->create(['product_id' => $product->id]);
    }

    public function test_every_returned_unit_goes_back_to_the_warehouse_that_shipped_it(): void
    {
        [$order, $one, $two] = $this->orderOfOneVariantSplitOverTwoWarehouses();
        $return = $this->approvedReturn($order, [[$one, 1], [$two, 2]]);

        resolve(ProcessReturnRequest::class)->restock($return, User::factory()->create());

        $this->assertSame([1, 2], $this->stock(), 'One unit back at the first warehouse, two at the second.');
        $this->assertSame(OrderReturnRequest::STATUS_RESTOCKED, $return->fresh()->status);

        // Restocking again changes nothing.
        resolve(ProcessReturnRequest::class)->restock($return, User::factory()->create());
        $this->assertSame([1, 2], $this->stock());
    }

    public function test_part_of_a_product_shipped_from_two_warehouses_waits_for_staff_to_choose(): void
    {
        [$order, , $two] = $this->orderOfOneVariantSplitOverTwoWarehouses();
        $return = $this->approvedReturn($order, [[$two, 2]]);

        $refusal = null;

        try {
            resolve(ProcessReturnRequest::class)->restock($return, User::factory()->create());
        } catch (RuntimeException $e) {
            $refusal = $e->getMessage();
        }

        $this->assertSame(__('Barang retur ini dikirim dari beberapa gudang. Pilih gudang penerima untuk mengembalikan stoknya.'), $refusal, 'Two of three units are not credited to a warehouse nobody chose.');

        $this->assertSame([0, 0], $this->stock(), 'Nothing is credited.');
        $this->assertSame(OrderReturnRequest::STATUS_APPROVED, $return->fresh()->status);

        resolve(ProcessReturnRequest::class)->restock($return, User::factory()->create(), $this->second->id);
        $this->assertSame([0, 2], $this->stock(), 'The warehouse staff chose receives them.');
    }

    public function test_part_of_a_product_shipped_from_one_warehouse_goes_back_there(): void
    {
        [$order, , $two] = $this->orderOfOneVariantSplitOverTwoWarehouses(firstShips: 0);
        $return = $this->approvedReturn($order, [[$two, 1]]);

        resolve(ProcessReturnRequest::class)->restock($return, User::factory()->create());

        $this->assertSame([0, 1], $this->stock());
    }

    public function test_the_rest_of_an_order_returned_later_goes_back_where_it_came_from(): void
    {
        [$order, $one, $two] = $this->orderOfOneVariantSplitOverTwoWarehouses();
        $staff = User::factory()->create();
        resolve(ProcessReturnRequest::class)->restock($this->approvedReturn($order, [[$one, 1]]), $staff, $this->first->id);

        // The two units left were all shipped from the second warehouse.
        resolve(ProcessReturnRequest::class)->restock($this->approvedReturn($order, [[$two, 2]]), $staff);

        $this->assertSame([1, 2], $this->stock());
    }

    public function test_the_order_page_restocks_to_the_warehouses_that_shipped_the_units(): void
    {
        [$order, $one, $two] = $this->orderOfOneVariantSplitOverTwoWarehouses();
        $return = $this->approvedReturn($order, [[$one, 1], [$two, 2]]);

        Livewire::actingAs($this->admin())
            ->test(OrderFinanceOpsPanel::class, ['order' => $order])
            ->call('restockReturn', $return->id);

        $this->assertSame([1, 2], $this->stock(), 'Not all three units at the default warehouse.');
    }

    /**
     * An order of two lines of one variant (one unit and two units) whose
     * parcels shipped $firstShips units from the first warehouse and the
     * rest from the second.
     *
     * @return array{0: Order, 1: OrderItem, 2: OrderItem}
     */
    private function orderOfOneVariantSplitOverTwoWarehouses(int $firstShips = 1): array
    {
        $order = Order::factory()->create([
            'number' => 'ORD-RMA-'.uniqid(),
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'price_amount' => 150000,
            'status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Delivered,
        ]);
        $items = [];

        foreach ([1, 2] as $quantity) {
            $items[] = OrderItem::query()->create([
                'order_id' => $order->id,
                'product_type' => $this->variant->getMorphClass(),
                'product_id' => $this->variant->id,
                'name' => 'Kaos',
                'sku' => 'KAOS-'.$quantity,
                'quantity' => $quantity,
                'unit_price_amount' => 50000,
            ]);
        }

        foreach ([$this->first->id => $firstShips, $this->second->id => 3 - $firstShips] as $inventoryId => $qty) {
            if ($qty < 1) {
                continue;
            }

            $shipment = OrderShipment::query()->create(['order_id' => $order->id, 'inventory_id' => $inventoryId, 'status' => 'delivered', 'cost' => 15000]);
            $shipment->lines()->create(['purchasable_type' => $this->variant->getMorphClass(), 'purchasable_id' => $this->variant->id, 'qty' => $qty]);
        }

        return [$order, $items[0], $items[1]];
    }

    /**
     * @param  list<array{0: OrderItem, 1: int}>  $items
     */
    private function approvedReturn(Order $order, array $items): OrderReturnRequest
    {
        return OrderReturnRequest::query()->create([
            'order_id' => $order->id,
            'user_id' => $order->customer_id,
            'status' => OrderReturnRequest::STATUS_APPROVED,
            'reason' => 'damaged',
            'items' => array_map(static fn (array $entry): array => ['order_item_id' => $entry[0]->id, 'qty' => $entry[1]], $items),
        ]);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function stock(): array
    {
        return [(int) $this->variant->stockInventory($this->first->id), (int) $this->variant->stockInventory($this->second->id)];
    }

    private function admin(): User
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }
}
