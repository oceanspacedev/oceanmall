<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Cpanel\ProcessReturnRequest;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\FinanceReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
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

    /**
     * Older rows and imports may name an item's SKU by its class instead of
     * its alias. It is the same SKU: one glass shipped from each warehouse
     * comes back to Cirebon once, and a deleted bundle still credits its
     * components once per warehouse.
     */
    public function test_an_item_that_names_its_sku_by_class_is_restocked_once_per_unit(): void
    {
        foreach ([$this->cirebon, $this->bandung] as $warehouse) {
            $this->stockIn($this->glass, $warehouse, 1);
            $this->stockIn($this->case, $warehouse, 1);
        }
        $glasses = $this->delivered($this->ordered([[$this->glass, 2]]));
        $this->stockIn($this->glass, $this->cirebon, 1);
        $this->stockIn($this->glass, $this->bandung, 1);
        $this->linkBundle();
        $bundles = $this->delivered($this->ordered([[$this->bundle, 2]]));
        $this->bundle->delete();
        $staff = User::factory()->create();

        foreach ([$glasses, $bundles] as $order) {
            $item = $order->items()->sole();
            OrderItem::query()->whereKey($item->id)->update(['product_type' => $item->product_type === 'variant' ? ProductVariant::class : $item->product_type]);
            $restock = fn () => resolve(ProcessReturnRequest::class)->restock($this->approvedReturn($order, [[$item->fresh(), 1]]), $staff, $this->cirebon->id);
            $restock();
            $refusal = null;

            try {
                $restock();
            } catch (RuntimeException $e) {
                $refusal = $e->getMessage();
            }

            $this->assertSame(__('Gudang ini hanya mengirim :units unit barang retur ini yang belum kembali. Pilih gudang yang mengirimnya.', ['units' => 0]), $refusal);
        }

        $this->assertSame([2, 0], $this->own($this->glass), 'One glass back from the glasses, one from a bundle.');
        $this->assertSame([1, 0], $this->own($this->case));
    }

    private function deliveredOrderOfTwoBundlesAndAGlass(): Order
    {
        $this->stockIn($this->case, $this->cirebon, 20);
        $this->stockIn($this->glass, $this->cirebon, 10);
        $this->linkBundle();

        $order = $this->ordered([[$this->bundle, 2], [$this->glass, 1]]);
        $this->assertSame([18, 0], $this->own($this->case));
        $this->assertSame([7, 0], $this->own($this->glass));

        return $this->delivered($order);
    }

    /** @return array{0: OrderItem, 1: OrderItem} the bundle's line, the glass's line */
    private function lines(Order $order): array
    {
        $items = $order->items()->get()->keyBy('product_id');

        return [$items[$this->bundle->id], $items[$this->glass->id]];
    }

    private function costOfGoods(Order $order): int
    {
        return FinanceReportService::costOfGoods(Order::query()->with('items')->findOrFail($order->id));
    }
}
