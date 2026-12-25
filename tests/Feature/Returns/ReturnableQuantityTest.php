<?php

declare(strict_types=1);

namespace Tests\Feature\Returns;

use App\Actions\Account\SubmitReturnRequest;
use App\Actions\Cpanel\ProcessReturnRequest;
use App\Actions\Shipping\SyncOrderShippingFromShipments;
use App\Models\OrderReturnRequest;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Tests\TestCase;

/**
 * A line's returnable quantity is what its live parcels (not cancelled, not
 * replaced by a reship) delivered, less what returns of the order already
 * claim. The customer's request (web and app), staff approval and the
 * restock all hold to it, and the restock credits a warehouse at most the
 * units it shipped and has not had back, also when staff name the
 * receiving warehouse. Units a cancelled parcel released were already put
 * back: they are never credited again.
 *
 * Before, warehouse A shipped one unit and B's parcel of two was cancelled
 * (its two units released back to B); the customer returned all three,
 * staff approved and restocked, and A was credited three units: five
 * credits for three units reserved.
 */
final class ReturnableQuantityTest extends TestCase
{
    use RefreshDatabase;

    private Inventory $first;

    private Inventory $second;

    private ProductVariant $variant;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->first = Inventory::factory()->create(['is_default' => true]);
        $this->second = Inventory::factory()->create(['is_default' => false, 'country_id' => $this->first->country_id]);
        $product = Product::factory()->variant()->create(['is_visible' => true, 'published_at' => now()->subDay()]);
        $this->variant = ProductVariant::factory()->create(['product_id' => $product->id]);
        $this->customer = User::factory()->create();
    }

    public function test_the_app_refuses_a_return_of_units_a_cancelled_parcel_never_delivered(): void
    {
        [$order, $line] = $this->orderOfThreeUnits(firstShips: 1, secondCancelled: true);
        Sanctum::actingAs($this->customer);

        $this->postJson("/api/v1/orders/{$order->number}/returns", $this->returnForm($line, 3))
            ->assertStatus(422)
            ->assertJsonPath('message', __('Jumlah retur untuk :name melebihi sisa qty yang tersedia (:remaining).', ['name' => 'Kaos', 'remaining' => 1]));
        $this->assertSame(0, OrderReturnRequest::query()->count());

        $this->postJson("/api/v1/orders/{$order->number}/returns", $this->returnForm($line, 1))->assertCreated();
        $this->postJson("/api/v1/orders/{$order->number}/returns", $this->returnForm($line, 1))->assertStatus(422);
        $this->assertSame(1, OrderReturnRequest::query()->count(), 'The delivered unit is returned once.');
    }

    public function test_the_website_refuses_a_return_of_units_a_cancelled_parcel_never_delivered(): void
    {
        [$order, $line] = $this->orderOfThreeUnits(firstShips: 1, secondCancelled: true);

        $this->actingAs($this->customer)
            ->post(route('account.orders.returns.store', $order), $this->returnForm($line, 3))
            ->assertSessionHasErrors('items');

        $this->assertSame(0, OrderReturnRequest::query()->count());
    }

    /**
     * The order pages offer a return only for units still left to return.
     * Before, the button and every line at its ordered quantity stayed once
     * all of it was in a return, and the form could only be refused.
     */
    public function test_the_app_offers_only_what_is_left_to_return(): void
    {
        [$order, $line] = $this->orderOfThreeUnits(firstShips: 1, secondCancelled: false);
        Sanctum::actingAs($this->customer);
        $offered = fn (): TestResponse => $this->getJson("/api/v1/orders/{$order->number}")->assertOk();

        $offered()->assertJsonPath('data.can_request_return', true)->assertJsonPath('data.items.0.returnable_quantity', 3);

        $this->postJson("/api/v1/orders/{$order->number}/returns", $this->returnForm($line, 2))->assertCreated();
        $offered()->assertJsonPath('data.can_request_return', true)->assertJsonPath('data.items.0.returnable_quantity', 1);

        $this->postJson("/api/v1/orders/{$order->number}/returns", $this->returnForm($line, 1))->assertCreated();
        $offered()->assertJsonPath('data.can_request_return', false)->assertJsonPath('data.items.0.returnable_quantity', 0);

        // A return staff rejected claims nothing: its unit is offered again.
        OrderReturnRequest::query()->latest('id')->firstOrFail()->update(['status' => OrderReturnRequest::STATUS_REJECTED]);
        $offered()->assertJsonPath('data.can_request_return', true)->assertJsonPath('data.items.0.returnable_quantity', 1);
    }

    public function test_the_website_offers_only_what_a_parcel_delivered_and_no_return_claims(): void
    {
        [$order, $line] = $this->orderOfThreeUnits(firstShips: 1, secondCancelled: true);
        $page = fn (): TestResponse => $this->actingAs($this->customer)->get(route('account.orders.show', $order))->assertOk();

        $page()->assertInertia(fn (AssertableInertia $inertia) => $inertia
            ->where('canRequestReturn', true)
            ->where("returnableQuantities.{$line->id}", 1));

        $this->returnRequest($order, [[$line, 1]], OrderReturnRequest::STATUS_REQUESTED);

        $page()->assertInertia(fn (AssertableInertia $inertia) => $inertia
            ->where('canRequestReturn', false)
            ->where("returnableQuantities.{$line->id}", 0));
    }

    public function test_an_order_past_the_return_window_offers_no_line(): void
    {
        [$order] = $this->orderOfThreeUnits(firstShips: 1, secondCancelled: false);
        Order::query()->whereKey($order->id)->update(['updated_at' => now()->subDays(SubmitReturnRequest::WINDOW_DAYS + 1)]);
        Sanctum::actingAs($this->customer);

        $this->getJson("/api/v1/orders/{$order->number}")
            ->assertOk()
            ->assertJsonPath('data.can_request_return', false)
            ->assertJsonPath('data.items.0.returnable_quantity', 0);
        $this->assertSame([], resolve(SubmitReturnRequest::class)->returnable($order->fresh()));
    }

    public function test_staff_cannot_approve_more_than_was_delivered(): void
    {
        [$order, $line] = $this->orderOfThreeUnits(firstShips: 1, secondCancelled: true);
        $return = $this->returnRequest($order, [[$line, 3]], OrderReturnRequest::STATUS_REQUESTED);

        $this->assertRefused(fn () => resolve(ProcessReturnRequest::class)->approve($return, User::factory()->create()));

        $this->assertSame(OrderReturnRequest::STATUS_REQUESTED, $return->fresh()->status);
    }

    public function test_the_restock_never_credits_units_a_cancelled_parcel_released(): void
    {
        [$order, $line] = $this->orderOfThreeUnits(firstShips: 1, secondCancelled: true);
        $return = $this->returnRequest($order, [[$line, 3]]);
        $staff = User::factory()->create();

        $this->assertRefused(fn () => resolve(ProcessReturnRequest::class)->restock($return, $staff));
        $this->assertRefused(fn () => resolve(ProcessReturnRequest::class)->restock($return, $staff, $this->first->id), 'A receiving warehouse does not lift the cap.');

        $this->assertSame([0, 0], $this->stock(), 'Not three units credited to the first warehouse.');
        $this->assertSame(OrderReturnRequest::STATUS_APPROVED, $return->fresh()->status);
    }

    public function test_the_delivered_unit_goes_back_to_the_warehouse_that_shipped_it(): void
    {
        [$order, $line] = $this->orderOfThreeUnits(firstShips: 1, secondCancelled: true);
        $return = $this->returnRequest($order, [[$line, 1]], OrderReturnRequest::STATUS_REQUESTED);
        $staff = User::factory()->create();

        resolve(ProcessReturnRequest::class)->approve($return, $staff);
        resolve(ProcessReturnRequest::class)->restock($return, $staff);

        $this->assertSame([1, 0], $this->stock());
        $this->assertSame(ShippingStatus::Returned, $order->fresh()->shipping_status, 'The two units of the cancelled parcel are not waited for.');
    }

    public function test_a_later_parcel_scan_keeps_the_goods_sent_back_and_the_way_to_return_the_rest(): void
    {
        [$order, $line] = $this->partlyDeliveredOrder('in_transit');
        $return = $this->returnRequest($order, [[$line, 1]]);
        resolve(ProcessReturnRequest::class)->restock($return, User::factory()->create());

        $this->assertSame(ShippingStatus::PartiallyReturned, $order->fresh()->shipping_status, 'Two units are still on their way.');

        OrderShipment::query()->where('order_id', $order->id)->update(['status' => 'delivered']);
        $synced = resolve(SyncOrderShippingFromShipments::class)->handle($order->fresh());

        $this->assertSame(ShippingStatus::PartiallyReturned, $synced->shipping_status);
        $this->assertSame(OrderStatus::Completed, $synced->status);
        $this->assertSame([(int) $line->id => 2], resolve(SubmitReturnRequest::class)->returnable($synced));

        resolve(ProcessReturnRequest::class)->restock($this->returnRequest($order, [[$line, 2]]), User::factory()->create());
        $this->assertSame(ShippingStatus::Returned, resolve(SyncOrderShippingFromShipments::class)->handle($order->fresh())->shipping_status);
    }

    public function test_a_processing_order_with_one_return_received_still_takes_another(): void
    {
        $order = $this->order(OrderStatus::Processing, ShippingStatus::PartiallyDelivered);
        $line = $this->line($order, 3);
        $this->parcel($order, $this->first, 2);
        $this->parcel($order, $this->second, 1, 'in_transit');
        resolve(ProcessReturnRequest::class)->restock($this->returnRequest($order, [[$line, 1]]), User::factory()->create());

        $this->assertSame([(int) $line->id => 1], resolve(SubmitReturnRequest::class)->returnable($order->fresh()));
    }

    public function test_a_full_return_after_one_parcel_was_cancelled_credits_only_what_shipped(): void
    {
        // Two lines of one variant: one unit from A, two from B, B's parcel cancelled.
        $order = $this->order();
        $one = $this->line($order, 1);
        $two = $this->line($order, 2);
        $this->parcel($order, $this->first, 1);
        $this->parcel($order, $this->second, 2, 'cancelled');
        $return = $this->returnRequest($order, [[$one, 1], [$two, 2]]);

        $this->assertRefused(fn () => resolve(ProcessReturnRequest::class)->restock($return, User::factory()->create()));

        $this->assertSame([0, 0], $this->stock(), 'Not [3, 0]: B never shipped its two units.');
    }

    public function test_a_receiving_warehouse_is_credited_at_most_what_it_shipped(): void
    {
        $order = $this->order();
        $one = $this->line($order, 1);
        $two = $this->line($order, 2);
        $this->parcel($order, $this->first, 1);
        $this->parcel($order, $this->second, 2);
        $return = $this->returnRequest($order, [[$two, 2]]);
        $staff = User::factory()->create();

        $this->assertRefused(fn () => resolve(ProcessReturnRequest::class)->restock($return, $staff, $this->first->id));
        $this->assertSame([0, 0], $this->stock());

        resolve(ProcessReturnRequest::class)->restock($return, $staff, $this->second->id);
        $this->assertSame([0, 2], $this->stock());

        // The unit left came from the first warehouse.
        resolve(ProcessReturnRequest::class)->restock($this->returnRequest($order, [[$one, 1]]), $staff);
        $this->assertSame([1, 2], $this->stock());
    }

    public function test_an_order_whose_parcels_listed_no_lines_returns_as_before(): void
    {
        $order = $this->order();
        $line = $this->line($order, 3);
        OrderShipment::query()->create(['order_id' => $order->id, 'inventory_id' => $this->first->id, 'status' => 'delivered', 'cost' => 15000]);
        Sanctum::actingAs($this->customer);

        $this->postJson("/api/v1/orders/{$order->number}/returns", $this->returnForm($line, 3))->assertCreated();
        $return = OrderReturnRequest::query()->sole();
        $staff = User::factory()->create();
        resolve(ProcessReturnRequest::class)->approve($return, $staff);
        resolve(ProcessReturnRequest::class)->restock($return, $staff, $this->first->id);

        $this->assertSame([3, 0], $this->stock());
    }

    /**
     * A paid order still being shipped: the first warehouse's parcel of one
     * unit arrived, the second warehouse's two units still wait to ship.
     * Before, those two counted as delivered: the customer returned three,
     * staff approved and restocked [1, 2], and the second warehouse got two
     * saleable units that were still reserved for the parcel.
     */
    public function test_units_of_a_parcel_still_waiting_to_ship_are_not_returnable(): void
    {
        [$order, $line] = $this->partlyDeliveredOrder(secondStatus: 'pending');
        Sanctum::actingAs($this->customer);

        $this->postJson("/api/v1/orders/{$order->number}/returns", $this->returnForm($line, 3))
            ->assertStatus(422)
            ->assertJsonPath('message', __('Jumlah retur untuk :name melebihi sisa qty yang tersedia (:remaining).', ['name' => 'Kaos', 'remaining' => 1]));
        $this->assertSame(0, OrderReturnRequest::query()->count());

        $this->postJson("/api/v1/orders/{$order->number}/returns", $this->returnForm($line, 1))->assertCreated();
    }

    public function test_staff_cannot_approve_or_restock_units_of_a_parcel_still_waiting_to_ship(): void
    {
        [$order, $line] = $this->partlyDeliveredOrder(secondStatus: 'pending');
        $staff = User::factory()->create();
        $requested = $this->returnRequest($order, [[$line, 3]], OrderReturnRequest::STATUS_REQUESTED);

        $this->assertRefused(fn () => resolve(ProcessReturnRequest::class)->approve($requested, $staff));
        $this->assertSame(OrderReturnRequest::STATUS_REQUESTED, $requested->fresh()->status);

        $approved = $this->returnRequest($order, [[$line, 3]]);
        $this->assertRefused(fn () => resolve(ProcessReturnRequest::class)->restock($approved, $staff));
        $this->assertRefused(fn () => resolve(ProcessReturnRequest::class)->restock($approved, $staff, $this->second->id), 'The pending parcel\'s warehouse is not credited either.');

        $this->assertSame([0, 0], $this->stock(), 'Not [1, 2]: the two pending units are still reserved for shipment.');
    }

    public function test_units_on_their_way_or_sent_back_to_the_store_are_not_returnable(): void
    {
        foreach (['in_transit', 'returned', 'delivery_failed'] as $status) {
            [$order, $line] = $this->partlyDeliveredOrder(secondStatus: $status);
            $return = $this->returnRequest($order, [[$line, 3]], OrderReturnRequest::STATUS_REQUESTED);

            $this->assertRefused(fn () => resolve(ProcessReturnRequest::class)->approve($return, User::factory()->create()), "A {$status} parcel did not reach the customer.");
        }

        // Nor once the order is completed, for a parcel that failed or went back.
        foreach (['returned', 'delivery_failed'] as $status) {
            $order = $this->order();
            $line = $this->line($order, 3);
            $this->parcel($order, $this->first, 1);
            $this->parcel($order, $this->second, 2, $status);
            $return = $this->returnRequest($order, [[$line, 3]], OrderReturnRequest::STATUS_REQUESTED);

            $this->assertRefused(fn () => resolve(ProcessReturnRequest::class)->approve($return, User::factory()->create()), "A {$status} parcel of a completed order did not reach the customer.");
        }
    }

    /**
     * A completed order was received: staff completed it (a parcel no
     * provider tracks keeps its last status; one picked up at the store
     * never got a label) or the customer confirmed it.
     */
    public function test_a_completed_order_counts_every_parcel_it_was_completed_with(): void
    {
        $order = $this->order();
        $line = $this->line($order, 3);
        $this->parcel($order, $this->first, 1, 'in_transit');
        $this->parcel($order, $this->second, 2, 'pending');
        Sanctum::actingAs($this->customer);

        $this->postJson("/api/v1/orders/{$order->number}/returns", $this->returnForm($line, 3))->assertCreated();
        $return = OrderReturnRequest::query()->sole();
        $staff = User::factory()->create();
        resolve(ProcessReturnRequest::class)->approve($return, $staff);
        resolve(ProcessReturnRequest::class)->restock($return, $staff);

        $this->assertSame([1, 2], $this->stock());
        $this->assertSame(ShippingStatus::Returned, resolve(SyncOrderShippingFromShipments::class)->handle($order->fresh())->shipping_status, 'A parcel update does not undo the return.');
    }

    /** Both read "partially returned"; only a buyer's own return leaves units in the buyer's hands. */
    public function test_a_parcel_the_courier_sent_back_offers_no_return(): void
    {
        $order = $this->order(OrderStatus::Processing, ShippingStatus::PartiallyReturned);
        $line = $this->line($order, 3);

        foreach (['returned', 'in_transit'] as $status) {
            OrderShipment::query()->create(['order_id' => $order->id, 'inventory_id' => $this->first->id, 'status' => $status, 'cost' => 15000]);
        }

        Sanctum::actingAs($this->customer);

        $this->postJson("/api/v1/orders/{$order->number}/returns", $this->returnForm($line, 3))->assertUnprocessable();

        // Completed by staff, its only parcel (no lines recorded) back at the store.
        $completed = $this->order();
        $line = $this->line($completed, 3);
        OrderShipment::query()->create(['order_id' => $completed->id, 'inventory_id' => $this->first->id, 'status' => 'returned', 'cost' => 15000]);

        $this->postJson("/api/v1/orders/{$completed->number}/returns", $this->returnForm($line, 3))->assertUnprocessable();
    }

    public function test_the_refund_of_a_return_starts_from_what_each_line_cost(): void
    {
        $order = $this->order();
        $full = $this->line($order, 1);
        $discounted = $this->line($order, 2);
        $discounted->forceFill(['discount_amount' => 30000])->save();

        $this->assertSame(85000, ProcessReturnRequest::paidForReturned($this->returnRequest($order, [[$full, 1], [$discounted, 1]])));
    }

    /**
     * @return array{0: Order, 1: OrderItem}
     */
    private function partlyDeliveredOrder(string $secondStatus): array
    {
        $order = $this->order(OrderStatus::Processing, ShippingStatus::PartiallyDelivered);
        $line = $this->line($order, 3);
        $this->parcel($order, $this->first, 1);
        $this->parcel($order, $this->second, 2, $secondStatus);

        return [$order, $line];
    }

    /**
     * One line of three units: $firstShips from the first warehouse (a
     * delivered parcel), the rest in a parcel from the second warehouse.
     *
     * @return array{0: Order, 1: OrderItem}
     */
    private function orderOfThreeUnits(int $firstShips, bool $secondCancelled): array
    {
        $order = $this->order();
        $line = $this->line($order, 3);
        $this->parcel($order, $this->first, $firstShips);
        $this->parcel($order, $this->second, 3 - $firstShips, $secondCancelled ? 'cancelled' : 'delivered');

        return [$order, $line];
    }

    private function order(OrderStatus $status = OrderStatus::Completed, ShippingStatus $shipping = ShippingStatus::Delivered): Order
    {
        return Order::factory()->create([
            'number' => 'ORD-RET-'.uniqid(),
            'customer_id' => $this->customer->id,
            'currency_code' => 'IDR',
            'price_amount' => 150000,
            'status' => $status,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => $shipping,
            'created_at' => now()->subDays(3),
            'updated_at' => now()->subDay(),
        ]);
    }

    private function line(Order $order, int $quantity): OrderItem
    {
        return OrderItem::query()->create([
            'order_id' => $order->id,
            'product_type' => $this->variant->getMorphClass(),
            'product_id' => $this->variant->id,
            'name' => 'Kaos',
            'sku' => 'KAOS-'.uniqid(),
            'quantity' => $quantity,
            'unit_price_amount' => 50000,
        ]);
    }

    private function parcel(Order $order, Inventory $inventory, int $units, string $status = 'delivered'): void
    {
        $shipment = OrderShipment::query()->create(['order_id' => $order->id, 'inventory_id' => $inventory->id, 'status' => $status, 'cost' => 15000]);
        $shipment->lines()->create(['purchasable_type' => $this->variant->getMorphClass(), 'purchasable_id' => $this->variant->id, 'qty' => $units]);
    }

    /**
     * @param  list<array{0: OrderItem, 1: int}>  $items
     */
    private function returnRequest(Order $order, array $items, string $status = OrderReturnRequest::STATUS_APPROVED): OrderReturnRequest
    {
        return OrderReturnRequest::query()->create([
            'order_id' => $order->id,
            'user_id' => $order->customer_id,
            'status' => $status,
            'reason' => 'damaged',
            'items' => array_map(static fn (array $entry): array => ['order_item_id' => $entry[0]->id, 'qty' => $entry[1]], $items),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function returnForm(OrderItem $line, int $qty): array
    {
        return ['reason' => 'damaged', 'description' => 'Rusak', 'items' => [['order_item_id' => $line->id, 'qty' => $qty]]];
    }

    /**
     * PHPUnit's own failure is a RuntimeException too: it is asserted
     * outside the try, never caught as the refusal.
     */
    private function assertRefused(callable $action, string $message = ''): void
    {
        $refused = false;

        try {
            $action();
        } catch (RuntimeException) {
            $refused = true;
        }

        $this->assertTrue($refused, $message !== '' ? $message : 'The return went through.');
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function stock(): array
    {
        return [(int) $this->variant->stockInventory($this->first->id), (int) $this->variant->stockInventory($this->second->id)];
    }
}
