<?php

declare(strict_types=1);

namespace Tests\Feature\Returns;

use App\Actions\Cpanel\ProcessReturnRequest;
use App\Models\OrderReturnRequest;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    private function order(): Order
    {
        return Order::factory()->create([
            'number' => 'ORD-RET-'.uniqid(),
            'customer_id' => $this->customer->id,
            'currency_code' => 'IDR',
            'price_amount' => 150000,
            'status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Delivered,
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

    private function assertRefused(callable $action, string $message = ''): void
    {
        try {
            $action();
            $this->fail($message !== '' ? $message : 'The return went through.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function stock(): array
    {
        return [(int) $this->variant->stockInventory($this->first->id), (int) $this->variant->stockInventory($this->second->id)];
    }
}
