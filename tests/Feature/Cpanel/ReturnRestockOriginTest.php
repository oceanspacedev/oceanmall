<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Actions\Cpanel\ProcessReturnRequest;
use App\Livewire\Shopper\OrderFinanceOpsPanel;
use App\Livewire\Shopper\Pages\OrderReturns;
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
        $this->assertSame(ShippingStatus::PartiallyReturned, $order->fresh()->shipping_status);

        // The two units left were all shipped from the second warehouse.
        resolve(ProcessReturnRequest::class)->restock($this->approvedReturn($order, [[$two, 2]]), $staff);

        $this->assertSame([1, 2], $this->stock());
        $this->assertSame(ShippingStatus::Returned, $order->fresh()->shipping_status, 'All three units came back, in two returns.');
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
     * A and B each delivered two units of one variant; the customer returned
     * three. Neither warehouse shipped three and three is not all four, so
     * the restock cannot pick the warehouses itself: staff split it.
     * Before, no selection, A and B were all refused and the approved
     * return could never be restocked.
     */
    public function test_staff_split_a_partial_return_over_the_warehouses_that_shipped_it(): void
    {
        [$order, $line] = $this->orderOfFourUnitsTwoFromEachWarehouse();
        $return = $this->approvedReturn($order, [[$line, 3]]);
        $staff = User::factory()->create();

        $this->assertRefusedWith(__('Barang retur ini dikirim dari beberapa gudang. Pilih gudang penerima untuk mengembalikan stoknya.'), fn () => resolve(ProcessReturnRequest::class)->restock($return, $staff));

        resolve(ProcessReturnRequest::class)->restock($return, $staff, split: [$line->id => [$this->first->id => 2, $this->second->id => 1]]);

        $this->assertSame([2, 1], $this->stock());
        $this->assertSame(OrderReturnRequest::STATUS_RESTOCKED, $return->fresh()->status);
    }

    public function test_a_split_credits_each_warehouse_at_most_what_it_shipped_and_adds_up_to_the_return(): void
    {
        [$order, $line] = $this->orderOfFourUnitsTwoFromEachWarehouse();
        $return = $this->approvedReturn($order, [[$line, 3]]);
        $staff = User::factory()->create();

        foreach ([
            'more than A shipped' => [$this->first->id => 3],
            'less than returned' => [$this->first->id => 1, $this->second->id => 1],
            'more than returned' => [$this->first->id => 2, $this->second->id => 2],
            'a warehouse that shipped none' => [$this->first->id => 2, Inventory::factory()->create(['country_id' => $this->first->country_id])->id => 1],
        ] as $case => $split) {
            $this->assertRefusedWith(null, fn () => resolve(ProcessReturnRequest::class)->restock($return, $staff, split: [$line->id => $split]), $case);
        }

        $this->assertSame([0, 0], $this->stock(), 'A refused split credits nothing.');
        $this->assertSame(OrderReturnRequest::STATUS_APPROVED, $return->fresh()->status);

        // A unit already back at A leaves one to split there.
        resolve(ProcessReturnRequest::class)->restock($this->approvedReturn($order, [[$line, 1]]), $staff, $this->first->id);
        $this->assertRefusedWith(null, fn () => resolve(ProcessReturnRequest::class)->restock($return, $staff, split: [$line->id => [$this->first->id => 2, $this->second->id => 1]]), 'A had one unit left');
        resolve(ProcessReturnRequest::class)->restock($return, $staff, split: [$line->id => [$this->first->id => 1, $this->second->id => 2]]);
        $this->assertSame([2, 2], $this->stock());
    }

    public function test_the_returns_page_restocks_the_split_staff_entered(): void
    {
        [$order, $line] = $this->orderOfFourUnitsTwoFromEachWarehouse();
        $return = $this->approvedReturn($order, [[$line, 3]]);

        Livewire::actingAs($this->admin())
            ->test(OrderReturns::class)
            ->set('statusFilter', OrderReturnRequest::STATUS_APPROVED)
            ->callTableAction('restockReturn', $return, data: ['split' => [
                'item_'.$line->id => ['inventory_'.$this->first->id => 2, 'inventory_'.$this->second->id => 1],
            ]])
            ->assertHasNoTableActionErrors();

        $this->assertSame([2, 1], $this->stock());
        $this->assertSame(OrderReturnRequest::STATUS_RESTOCKED, $return->fresh()->status);
    }

    /**
     * Staff entered 0 and 0 for a return of all four units. Before, the
     * zeros were dropped before the sum was checked, the split counted as
     * not entered, and the restock spread the units itself (2 + 2): the
     * return was marked restocked with nothing staff entered.
     */
    public function test_an_entered_split_must_add_up_even_when_it_is_all_zeros(): void
    {
        [$order, $line] = $this->orderOfFourUnitsTwoFromEachWarehouse();
        $return = $this->approvedReturn($order, [[$line, 4]]);
        $staff = User::factory()->create();

        $this->assertRefusedWith(
            __('Pembagian per gudang (:total unit) harus sama dengan jumlah barang retur (:qty unit).', ['total' => 0, 'qty' => 4]),
            fn () => resolve(ProcessReturnRequest::class)->restock($return, $staff, split: [$line->id => [$this->first->id => 0, $this->second->id => 0]]),
        );
        $this->assertRefusedWith(null, fn () => resolve(ProcessReturnRequest::class)->restock($return, $staff, split: [$line->id => [$this->first->id => 0]]), 'one zero entered');
        $this->assertSame([0, 0], $this->stock(), 'A refused split credits nothing.');
        $this->assertSame(OrderReturnRequest::STATUS_APPROVED, $return->fresh()->status);

        // No split entered: every unit goes back where it shipped from.
        resolve(ProcessReturnRequest::class)->restock($return, $staff);
        $this->assertSame([2, 2], $this->stock());
    }

    public function test_the_returns_page_refuses_an_entered_split_that_does_not_add_up(): void
    {
        [$order, $line] = $this->orderOfFourUnitsTwoFromEachWarehouse();
        $return = $this->approvedReturn($order, [[$line, 4]]);
        $admin = $this->admin();
        $field = sprintf('split.item_%d.inventory_%d', $line->id, $this->first->id);

        Livewire::actingAs($admin)
            ->test(OrderReturns::class)
            ->set('statusFilter', OrderReturnRequest::STATUS_APPROVED)
            ->callTableAction('restockReturn', $return, data: ['split' => [
                'item_'.$line->id => ['inventory_'.$this->first->id => 0, 'inventory_'.$this->second->id => 0],
            ]])
            ->assertHasTableActionErrors([$field]);

        $this->assertSame([0, 0], $this->stock(), 'Nothing is credited.');
        $this->assertSame(OrderReturnRequest::STATUS_APPROVED, $return->fresh()->status);

        // The fields left empty: the restock picks the warehouses itself.
        Livewire::actingAs($admin)
            ->test(OrderReturns::class)
            ->set('statusFilter', OrderReturnRequest::STATUS_APPROVED)
            ->callTableAction('restockReturn', $return, data: ['split' => [
                'item_'.$line->id => ['inventory_'.$this->first->id => null, 'inventory_'.$this->second->id => null],
            ]])
            ->assertHasNoTableActionErrors();

        $this->assertSame([2, 2], $this->stock());
        $this->assertSame(OrderReturnRequest::STATUS_RESTOCKED, $return->fresh()->status);
    }

    /**
     * Red came only from A; blue came from A (1) and B (2). Staff split
     * blue and picked B as the receiving warehouse. Before, B was applied
     * to red too, which B never shipped: the valid split was refused.
     * Without a split, a receiving warehouse that did not ship the units
     * is still refused.
     */
    public function test_the_receiving_warehouse_does_not_refuse_a_split_for_a_product_it_did_not_ship(): void
    {
        $red = ProductVariant::factory()->create(['product_id' => $this->variant->product_id]);
        $order = Order::factory()->create([
            'number' => 'ORD-RMA-'.uniqid(),
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'price_amount' => 250000,
            'status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Delivered,
        ]);
        $lines = [];

        foreach (['red' => [$red, 2], 'blue' => [$this->variant, 3]] as $name => [$variant, $quantity]) {
            $lines[$name] = OrderItem::query()->create([
                'order_id' => $order->id,
                'product_type' => $variant->getMorphClass(),
                'product_id' => $variant->id,
                'name' => 'Kaos '.$name,
                'sku' => 'KAOS-'.$name,
                'quantity' => $quantity,
                'unit_price_amount' => 50000,
            ]);
        }

        $fromFirst = OrderShipment::query()->create(['order_id' => $order->id, 'inventory_id' => $this->first->id, 'status' => 'delivered', 'cost' => 15000]);
        $fromFirst->lines()->create(['purchasable_type' => $red->getMorphClass(), 'purchasable_id' => $red->id, 'qty' => 2]);
        $fromFirst->lines()->create(['purchasable_type' => $this->variant->getMorphClass(), 'purchasable_id' => $this->variant->id, 'qty' => 1]);
        $fromSecond = OrderShipment::query()->create(['order_id' => $order->id, 'inventory_id' => $this->second->id, 'status' => 'delivered', 'cost' => 15000]);
        $fromSecond->lines()->create(['purchasable_type' => $this->variant->getMorphClass(), 'purchasable_id' => $this->variant->id, 'qty' => 2]);

        $return = $this->approvedReturn($order, [[$lines['red'], 2], [$lines['blue'], 3]]);
        $staff = User::factory()->create();
        $redStock = fn (): array => [(int) $red->stockInventory($this->first->id), (int) $red->stockInventory($this->second->id)];

        $this->assertRefusedWith(null, fn () => resolve(ProcessReturnRequest::class)->restock($return, $staff, $this->second->id), 'B shipped no red, and nothing is split');
        $this->assertSame([[0, 0], [0, 0]], [$redStock(), $this->stock()]);

        resolve(ProcessReturnRequest::class)->restock($return, $staff, $this->second->id, [$lines['blue']->id => [$this->first->id => 1, $this->second->id => 2]]);

        $this->assertSame([2, 0], $redStock(), 'Red goes back to A, the only warehouse that shipped it.');
        $this->assertSame([1, 2], $this->stock(), 'Blue as staff split it.');
        $this->assertSame(OrderReturnRequest::STATUS_RESTOCKED, $return->fresh()->status);
    }

    /**
     * One line of four units of the variant: two shipped (and delivered)
     * from each warehouse.
     *
     * @return array{0: Order, 1: OrderItem}
     */
    private function orderOfFourUnitsTwoFromEachWarehouse(): array
    {
        $order = Order::factory()->create([
            'number' => 'ORD-RMA-'.uniqid(),
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'price_amount' => 200000,
            'status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Delivered,
        ]);
        $line = OrderItem::query()->create([
            'order_id' => $order->id,
            'product_type' => $this->variant->getMorphClass(),
            'product_id' => $this->variant->id,
            'name' => 'Kaos',
            'sku' => 'KAOS-4',
            'quantity' => 4,
            'unit_price_amount' => 50000,
        ]);

        foreach ([$this->first->id, $this->second->id] as $inventoryId) {
            $shipment = OrderShipment::query()->create(['order_id' => $order->id, 'inventory_id' => $inventoryId, 'status' => 'delivered', 'cost' => 15000]);
            $shipment->lines()->create(['purchasable_type' => $this->variant->getMorphClass(), 'purchasable_id' => $this->variant->id, 'qty' => 2]);
        }

        return [$order, $line];
    }

    private function assertRefusedWith(?string $expected, callable $action, string $case = ''): void
    {
        $refusal = null;

        try {
            $action();
        } catch (RuntimeException $e) {
            $refusal = $e->getMessage();
        }

        $this->assertNotNull($refusal, 'The restock went through'.($case !== '' ? ': '.$case : '').'.');

        if ($expected !== null) {
            $this->assertSame($expected, $refusal);
        }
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
