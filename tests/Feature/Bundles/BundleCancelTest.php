<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Product\SaveBundle;
use App\Actions\Stock\ReleaseOrderShipmentStock;
use App\Models\OrderShipment;
use App\Models\Product;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Models\Order;
use Tests\TestCase;

/**
 * A cancelled order gives back what it took, from its own stock rows: the
 * components it took for each bundle, to the warehouse it took them from,
 * whatever staff linked since. An order sold before its SKU became a bundle
 * took the SKU's own stock, and gives back that.
 */
final class BundleCancelTest extends TestCase
{
    use BundleStore;
    use RefreshDatabase;

    public function test_a_cancel_before_pickup_gives_the_components_back_once_where_they_were_taken(): void
    {
        $order = $this->orderOfTwoBundlesFromBandung();

        $this->postJson("/api/v1/orders/{$order->number}/cancel", ['reason' => 'Salah pilih'])->assertOk();

        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame([20, 20], $this->own($this->case));
        $this->assertSame([0, 10], $this->own($this->glass));
        $this->assertSame([0, 0], $this->own($this->bundle));

        // Released once: a second release of the parcel gives nothing more.
        resolve(ReleaseOrderShipmentStock::class)->handle($order->refresh(), OrderShipment::query()->where('order_id', $order->id)->get());
        $this->postJson("/api/v1/orders/{$order->number}/cancel")->assertOk();
        $this->assertSame([20, 20], $this->own($this->case));
        $this->assertSame([0, 10], $this->own($this->glass));
    }

    /**
     * @return array<string, array{0: Closure(self): void}>
     */
    public static function changesAfterTheOrder(): array
    {
        return [
            'the bundle now holds two cases and a charger' => [static function (self $test): void {
                $charger = Product::factory()->standard()->create(['name' => 'Charger 20W', 'sku' => 'CHG-20']);
                $test->stockIn($charger, $test->bandung, 7);
                resolve(SaveBundle::class)->handle($test->bundle, [
                    ['type' => 'variant', 'id' => $test->case->id, 'quantity' => 2],
                    ['type' => 'product', 'id' => $charger->id, 'quantity' => 1],
                ]);
            }],
            'the SKU is no bundle any more' => [static fn (self $test) => resolve(SaveBundle::class)->handle($test->bundle, [])],
            'the bundle SKU was deleted' => [static fn (self $test) => $test->bundle->delete()],
        ];
    }

    /**
     * @param  Closure(self): void  $change
     */
    #[DataProvider('changesAfterTheOrder')]
    public function test_a_cancel_gives_back_what_the_order_took_whatever_changed_since(Closure $change): void
    {
        $order = $this->orderOfTwoBundlesFromBandung();
        $change($this);

        $this->postJson("/api/v1/orders/{$order->number}/cancel")->assertOk();

        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame([20, 20], $this->own($this->case), 'The two cases the order took are back in Bandung.');
        $this->assertSame([0, 10], $this->own($this->glass), 'The two glasses too.');
        $this->assertSame([0, 0], $this->own($this->bundle), 'Nothing goes to the bundle SKU itself.');
    }

    public function test_an_order_sold_before_its_sku_became_a_bundle_gives_back_the_skus_own_stock(): void
    {
        $this->stockIn($this->case, $this->cirebon, 20);
        $this->stockIn($this->glass, $this->cirebon, 10);
        $this->stockIn($this->bundle, $this->cirebon, 5);
        $order = $this->ordered([[$this->bundle, 2]]);
        $this->assertSame([3, 0], $this->own($this->bundle));

        // Staff link it afterwards: its own stock is emptied.
        $this->linkBundle();
        $this->assertSame([0, 0], $this->own($this->bundle));

        $this->postJson("/api/v1/orders/{$order->number}/cancel")->assertOk();

        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame([2, 0], $this->own($this->bundle), 'The two units the order took of the SKU itself.');
        $this->assertSame([20, 0], $this->own($this->case), 'No component was taken, none is credited.');
        $this->assertSame([10, 0], $this->own($this->glass));
    }

    /** Cases in both warehouses, glasses only in Bandung: the bundle ships from Bandung. */
    private function orderOfTwoBundlesFromBandung(): Order
    {
        $this->stockIn($this->case, $this->cirebon, 20);
        $this->stockIn($this->case, $this->bandung, 20);
        $this->stockIn($this->glass, $this->bandung, 10);
        $this->linkBundle();

        $order = $this->ordered([[$this->bundle, 2]]);

        $this->assertSame([20, 18], $this->own($this->case));
        $this->assertSame([0, 8], $this->own($this->glass));

        return $order;
    }
}
