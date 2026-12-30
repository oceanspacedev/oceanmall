<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Product\SaveBundle;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Stock\BundleContents;
use App\Stock\BundleItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;
use Tests\TestCase;

final class BundleContentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_contents_name_each_component_and_drop_the_product_name_of_the_bundles_own_product(): void
    {
        [$bundle, $case, $charger] = $this->skus();
        resolve(SaveBundle::class)->handle($bundle, [
            ['type' => 'variant', 'id' => $case->id, 'quantity' => 1],
            ['type' => 'product', 'id' => $charger->id, 'quantity' => 2],
        ]);

        DB::enableQueryLog();
        $contents = BundleContents::now('variant', [$bundle->id, $case->id]);
        $queries = count(DB::getQueryLog());

        $this->assertSame([$bundle->id], array_keys($contents));
        $this->assertSame(
            [['name' => 'Case Clear', 'quantity' => 1], ['name' => 'Charger 20W', 'quantity' => 2]],
            array_map(static fn (BundleItem $item): array => $item->toBuyer(), $contents[$bundle->id]),
        );
        $this->assertLessThanOrEqual(4, $queries);
        $this->assertFalse(BundleContents::isSameItem($contents[$bundle->id]));
    }

    public function test_an_order_keeps_the_contents_it_was_sold_with(): void
    {
        [$bundle, $case, $charger] = $this->skus();
        $order = Order::factory()->create();
        $inventory = Inventory::factory()->create();
        InventoryHistory::query()->forceCreate([
            'stockable_type' => 'variant', 'stockable_id' => $case->id, 'inventory_id' => $inventory->id,
            'quantity' => -6, 'bundle_units' => -2, 'bundle_type' => 'variant', 'bundle_id' => $bundle->id,
            'reference_type' => $order->getMorphClass(), 'reference_id' => $order->id,
        ]);
        resolve(SaveBundle::class)->handle($bundle, [['type' => 'product', 'id' => $charger->id, 'quantity' => 1]]);

        $contents = BundleContents::ofOrders([$order->id])[$order->id]['variant:'.$bundle->id];

        $this->assertCount(1, $contents);
        $this->assertSame(['name' => 'Case Clear', 'quantity' => 3], $contents[0]->toBuyer());
    }

    /** @return array{0: ProductVariant, 1: ProductVariant, 2: Product} */
    private function skus(): array
    {
        $listing = Product::factory()->create(['name' => 'Set iPhone 17', 'type' => ProductType::Variant]);
        $bundle = ProductVariant::query()->create(['product_id' => $listing->id, 'name' => 'Bundle Case + TG', 'sku' => 'SET-10']);
        $case = ProductVariant::query()->create(['product_id' => $listing->id, 'name' => 'Case Clear', 'sku' => 'SET-19']);
        $charger = Product::factory()->create(['name' => 'Charger 20W', 'sku' => 'CHG-20', 'type' => ProductType::Standard]);

        return [$bundle, $case, $charger];
    }
}
