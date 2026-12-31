<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Product\SaveBundle;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\SoldOut;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use LogicException;
use Shopper\Core\Enum\ProductType;
use Tests\TestCase;

/**
 * A bundle's stock is what its components make up, per warehouse: the web
 * product page, the app's product and the sold-out badge read it so. Before,
 * every bundle SKU had a stock of its own, typed in by staff.
 */
final class BundleStockTest extends TestCase
{
    use BundleStore;
    use RefreshDatabase;

    public function test_a_bundle_shows_what_its_components_make_up_on_the_web_and_in_the_app(): void
    {
        $this->stockIn($this->case, $this->cirebon, 20);
        $this->stockIn($this->glass, $this->cirebon, 3);
        $this->linkBundle();

        $this->assertSame(3, $this->webStock($this->bundle));
        $this->assertSame(3, $this->appStock($this->bundle));
        $this->assertSame(20, $this->webStock($this->case), 'A component keeps its own stock.');

        // Two glasses in one bundle: three glasses make one.
        $this->linkBundle(glasses: 2);

        $this->assertSame(1, $this->webStock($this->bundle));
        $this->assertSame(1, $this->appStock($this->bundle));
    }

    public function test_a_case_in_one_warehouse_and_its_glass_in_another_make_no_bundle(): void
    {
        $this->stockIn($this->case, $this->cirebon, 20);
        $this->stockIn($this->glass, $this->bandung, 3);
        $this->linkBundle();

        $this->assertSame(0, $this->webStock($this->bundle));
        $this->assertSame(0, $this->appStock($this->bundle));

        // A listing that sells only such a bundle is sold out.
        $solo = Product::factory()->create(['name' => 'Paket iPhone 17', 'type' => ProductType::Variant, 'is_visible' => true, 'published_at' => now()->subDay()]);
        $soloBundle = ProductVariant::query()->create(['product_id' => $solo->id, 'name' => 'Case + TG', 'sku' => 'PKT-1']);
        resolve(SaveBundle::class)->handle($soloBundle, [
            ['type' => 'variant', 'id' => $this->case->id, 'quantity' => 1],
            ['type' => 'variant', 'id' => $this->glass->id, 'quantity' => 1],
        ]);
        $this->assertSame([$solo->id => true], SoldOut::among([$solo]));

        $this->stockIn($this->glass, $this->cirebon, 1);
        $this->assertSame([$solo->id => false], SoldOut::among([$solo]));
    }

    public function test_a_bundle_whose_component_was_deleted_is_sold_out(): void
    {
        $this->stockIn($this->case, $this->cirebon, 20);
        $this->stockIn($this->glass, $this->cirebon, 3);
        $this->linkBundle();
        $this->glass->delete();

        $this->assertSame(0, $this->bundle->fresh()->stock);
        $this->assertSame(0, $this->bundle->fresh()->stockInventory($this->cirebon->id));
    }

    public function test_a_backorder_bundle_whose_component_was_deleted_shows_sold_out(): void
    {
        ProductVariant::query()->whereKey($this->bundle->id)->update(['allow_backorder' => true]);
        $standard = Product::factory()->standard()->create(['name' => 'Paket Hemat', 'slug' => 'paket-hemat', 'is_visible' => true, 'published_at' => now()->subDay(), 'allow_backorder' => true]);
        $this->linkBundle();
        resolve(SaveBundle::class)->handle($standard, [['type' => 'variant', 'id' => $this->glass->id, 'quantity' => 2]]);
        $sold = fn (): array => [
            collect($this->getJson('/api/v1/catalog/products/set-iphone-17')->assertOk()->json('data.variants'))->firstWhere('id', $this->bundle->id)['allow_backorder'],
            $this->getJson('/api/v1/catalog/products/paket-hemat')->assertOk()->json('data.allow_backorder'),
            SoldOut::among([$standard])[$standard->id],
        ];

        $this->assertSame([true, true, false], $sold(), 'Sold without stock while staff can get the goods.');

        $this->glass->delete();

        $this->assertSame([false, false, true], $sold());
        $this->get('/shop/set-iphone-17')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('product.variants', fn ($variants): bool => collect($variants)->firstWhere('id', $this->bundle->id)['allow_backorder'] === false)
            ->where('variantOptions.variantMap', fn ($variants): bool => collect($variants)->firstWhere('id', $this->bundle->id)['allow_backorder'] === false));
        $this->get('/shop/paket-hemat')->assertOk()->assertInertia(static fn (AssertableInertia $page) => $page->where('product.allow_backorder', false)->where('product.stock', 0));
    }

    public function test_a_product_without_variants_can_be_a_bundle(): void
    {
        $standard = Product::factory()->standard()->create(['name' => 'Paket Hemat', 'slug' => 'paket-hemat', 'is_visible' => true, 'published_at' => now()->subDay()]);
        $this->stockIn($this->case, $this->bandung, 4);
        $this->stockIn($this->glass, $this->bandung, 9);
        resolve(SaveBundle::class)->handle($standard, [
            ['type' => 'variant', 'id' => $this->case->id, 'quantity' => 2],
            ['type' => 'variant', 'id' => $this->glass->id, 'quantity' => 1],
        ]);

        $this->get('/shop/paket-hemat')->assertOk()->assertInertia(static fn (AssertableInertia $page) => $page->where('product.stock', 2));
        $this->getJson('/api/v1/catalog/products/paket-hemat')->assertOk()->assertJsonPath('data.stock', 2);
        $this->assertSame([$standard->id => false], SoldOut::among([$standard]));
    }

    public function test_a_bundles_stock_is_never_typed_in(): void
    {
        $this->linkBundle();

        $this->expectException(LogicException::class);

        $this->bundle->fresh()->mutateStock($this->cirebon->id, 5);
    }

    /**
     * A store without bundles reads stock with one query more than Shopper
     * did (which SKUs are bundles), whatever the number of SKUs.
     */
    public function test_a_store_without_bundles_reads_stock_with_one_query_more_per_batch(): void
    {
        foreach ([$this->case, $this->glass, $this->bundle] as $variant) {
            $this->stockIn($variant, $this->cirebon, 5);
        }

        $variants = new Collection([$this->case->fresh(), $this->glass->fresh(), $this->bundle->fresh()]);

        DB::enableQueryLog();
        ProductVariant::loadCurrentStock($variants);
        $this->assertCount(2, DB::getQueryLog(), 'One query for the recipes, one for the ledger sums.');
        $this->assertSame([5, 5, 5], $variants->map(static fn (ProductVariant $variant): int => $variant->stock)->all());

        DB::flushQueryLog();
        SoldOut::among([$this->listing]);
        $this->assertCount(4, DB::getQueryLog(), 'Products, variants, recipes, ledger sums.');

        DB::flushQueryLog();
        $this->assertSame(5, $this->case->fresh()->stockInventory($this->cirebon->id));
        $this->assertCount(3, DB::getQueryLog(), 'The variant, its recipe, its stock.');
        DB::disableQueryLog();
    }

    private function webStock(ProductVariant $variant): int
    {
        $stock = null;

        $this->get('/shop/set-iphone-17')->assertOk()->assertInertia(static function (AssertableInertia $page) use ($variant, &$stock): void {
            $stock = collect($page->toArray()['props']['product']['variants'])->firstWhere('id', $variant->id)['stock'];
        });

        return (int) $stock;
    }

    private function appStock(ProductVariant $variant): int
    {
        return (int) collect($this->getJson('/api/v1/catalog/products/set-iphone-17')->assertOk()->json('data.variants'))->firstWhere('id', $variant->id)['stock'];
    }
}
