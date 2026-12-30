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
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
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

    public function test_an_order_keeps_the_contents_and_names_it_was_sold_with(): void
    {
        [$bundle, $case, $charger] = $this->skus();
        resolve(SaveBundle::class)->handle($bundle, [['type' => 'variant', 'id' => $case->id, 'quantity' => 3]]);
        $order = Order::factory()->create();
        $this->item($order, $bundle);

        // Staff link it anew, rename the case, then delete it.
        resolve(SaveBundle::class)->handle($bundle, [['type' => 'product', 'id' => $charger->id, 'quantity' => 1]]);
        $case->update(['name' => 'Case Bening']);
        $case->delete();

        $this->assertEquals(
            [$order->id => ['variant:'.$bundle->id => [new BundleItem('variant', $case->id, 'Case Clear', 'SET-19', 3)]]],
            BundleContents::ofOrders([$order->id]),
        );
    }

    public function test_an_order_item_stores_what_its_sku_is_made_of_unless_it_is_given(): void
    {
        [$bundle, $case, $charger] = $this->skus();
        resolve(SaveBundle::class)->handle($bundle, [
            ['type' => 'variant', 'id' => $case->id, 'quantity' => 1],
            ['type' => 'product', 'id' => $charger->id, 'quantity' => 2],
        ]);
        $order = Order::factory()->create();

        $bundleItem = $this->item($order, $bundle);
        $plainItem = $this->item($order, $case);
        $given = $this->item($order, $bundle, [BundleContents::COLUMN => null]);

        $this->assertEquals(
            [new BundleItem('variant', $case->id, 'Case Clear', 'SET-19', 1), new BundleItem('product', $charger->id, 'Charger 20W', 'CHG-20', 2)],
            BundleContents::stored($bundleItem->fresh()->getAttribute(BundleContents::COLUMN)),
        );
        $this->assertNull($plainItem->fresh()->getAttribute(BundleContents::COLUMN));
        $this->assertNull($given->fresh()->getAttribute(BundleContents::COLUMN), 'A value given is kept, also null.');
    }

    /** @param  array<string, mixed>  $attributes */
    private function item(Order $order, ProductVariant $sku, array $attributes = []): OrderItem
    {
        return OrderItem::query()->create([
            'order_id' => $order->id, 'name' => $sku->name, 'sku' => $sku->sku, 'product_type' => 'variant',
            'product_id' => $sku->id, 'quantity' => 2, 'unit_price_amount' => 70000, ...$attributes,
        ]);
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
