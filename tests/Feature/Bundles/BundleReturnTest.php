<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Cpanel\ProcessReturnRequest;
use App\Models\OrderReturnRequest;
use App\Models\OrderShipment;
use App\Models\User;
use App\Support\FinanceReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Tests\TestCase;

/**
 * A bundle returned goes back to its components, once. In an order that also
 * sold the glass on its own, the bundle and the glass are two SKUs: what came
 * back of one never counts as the other's, for the return and for the cost of
 * the goods sold.
 */
final class BundleReturnTest extends TestCase
{
    use BundleStore;
    use RefreshDatabase;

    public function test_a_returned_bundle_credits_its_components_once_and_never_counts_as_the_single_glass(): void
    {
        $order = $this->deliveredOrderOfTwoBundlesAndAGlass();
        $staff = User::factory()->create();
        [$bundleLine, $glassLine] = $this->lines($order);

        $this->assertSame(2 * 30000 + 10000, $this->costOfGoods($order));

        resolve(ProcessReturnRequest::class)->restock($this->approvedReturn($order, [[$bundleLine, 2]]), $staff);
        $this->assertSame([20, 0], $this->own($this->case));
        $this->assertSame([9, 0], $this->own($this->glass), 'Two glasses back from the two bundles.');
        $this->assertSame([0, 0], $this->own($this->bundle));
        $this->assertSame(10000, $this->costOfGoods($order), 'Only the single glass is still sold.');

        // The single glass was not returned yet: the bundles' glasses are not its.
        resolve(ProcessReturnRequest::class)->restock($this->approvedReturn($order, [[$glassLine, 1]]), $staff);
        $this->assertSame([10, 0], $this->own($this->glass));
        $this->assertSame(0, $this->costOfGoods($order));
        $this->assertSame(ShippingStatus::Returned, $order->refresh()->shipping_status);

        // Both bundles are back already.
        $refusal = null;

        try {
            resolve(ProcessReturnRequest::class)->restock($this->approvedReturn($order, [[$bundleLine, 1]]), $staff);
        } catch (RuntimeException $e) {
            $refusal = $e->getMessage();
        }

        $this->assertSame(__('Barang retur ini melebihi yang diterima pelanggan: tinggal :units unit yang bisa dikembalikan ke stok.', ['units' => 0]), $refusal);
        $this->assertSame([20, 0], $this->own($this->case));
    }

    public function test_a_returned_bundle_whose_sku_was_deleted_still_credits_its_components(): void
    {
        $order = $this->deliveredOrderOfTwoBundlesAndAGlass();
        [$bundleLine] = $this->lines($order);
        $this->bundle->delete();

        resolve(ProcessReturnRequest::class)->restock($this->approvedReturn($order, [[$bundleLine, 1]]), User::factory()->create());

        $this->assertSame([19, 0], $this->own($this->case), 'The case and the glass are still sold: they go back into stock.');
        $this->assertSame([8, 0], $this->own($this->glass));
    }

    public function test_the_cost_of_a_cancelled_order_counts_each_sold_unit_once(): void
    {
        $this->stockIn($this->case, $this->cirebon, 20);
        $this->stockIn($this->glass, $this->cirebon, 10);
        $this->linkBundle();

        // Cancelled once the courier had the parcel: nothing came back.
        $lost = $this->ordered([[$this->bundle, 2], [$this->glass, 1]]);
        Order::query()->whereKey($lost->id)->update(['status' => OrderStatus::Cancelled->value, 'cancelled_at' => now()]);
        $this->assertSame(2 * 30000 + 10000, $this->costOfGoods($lost), 'Two bundles and one glass, not three glasses.');

        // Cancelled before pickup: everything came back.
        $withdrawn = $this->ordered([[$this->bundle, 2], [$this->glass, 1]]);
        $this->postJson("/api/v1/orders/{$withdrawn->number}/cancel")->assertOk();
        $this->assertSame(0, $this->costOfGoods($withdrawn));
    }

    private function deliveredOrderOfTwoBundlesAndAGlass(): Order
    {
        $this->stockIn($this->case, $this->cirebon, 20);
        $this->stockIn($this->glass, $this->cirebon, 10);
        $this->linkBundle();

        $order = $this->ordered([[$this->bundle, 2], [$this->glass, 1]]);
        $this->assertSame([18, 0], $this->own($this->case));
        $this->assertSame([7, 0], $this->own($this->glass));

        OrderShipment::query()->where('order_id', $order->id)->update(['status' => 'delivered']);
        Order::query()->whereKey($order->id)->update([
            'status' => OrderStatus::Completed->value,
            'payment_status' => PaymentStatus::Paid->value,
            'shipping_status' => ShippingStatus::Delivered->value,
        ]);

        return $order->refresh();
    }

    /** @return array{0: OrderItem, 1: OrderItem} the bundle's line, the glass's line */
    private function lines(Order $order): array
    {
        $items = $order->items()->get()->keyBy('product_id');

        return [$items[$this->bundle->id], $items[$this->glass->id]];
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

    private function costOfGoods(Order $order): int
    {
        return FinanceReportService::costOfGoods(Order::query()->with('items')->findOrFail($order->id));
    }
}
