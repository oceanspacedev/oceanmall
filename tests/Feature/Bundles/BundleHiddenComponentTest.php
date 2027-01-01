<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Cpanel\ProcessReturnRequest;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Stock\StockLevels;
use App\Stock\StockRecipe;
use App\Stock\StockRecipes;
use App\Support\BuyerBundleItems;
use App\Support\CatalogCache;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;
use Tests\TestCase;

/**
 * The bundle's glass is a variant of its own listing, which staff hide or
 * schedule for later (next week, or this afternoon). The bundle then cannot be
 * sold, as one whose glass was deleted: nobody may buy, or read the name of, a
 * product the store does not show. Its glass is still a product, though: an
 * order placed before gives it back on a cancel or a return, and staff can
 * move it.
 *
 * Each test runs at nine in the morning, so a part scheduled for three hours
 * later is scheduled for later today.
 */
final class BundleHiddenComponentTest extends TestCase
{
    use BundleStore;
    use RefreshDatabase;

    private Product $glasses;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->addDay()->setTime(9, 0));
        $this->withoutVite();
        $this->glasses = Product::factory()->create([
            'name' => 'Glass Rahasia 18', 'slug' => 'glass-rahasia-18', 'type' => ProductType::Variant,
            'is_visible' => true, 'published_at' => now()->subDay(),
        ]);
        $this->glass->update(['product_id' => $this->glasses->id]);
        $this->stockIn($this->case, $this->cirebon, 10);
        $this->stockIn($this->glass, $this->cirebon, 10);
        $this->stockIn($this->case, $this->bandung, 10);
        $this->stockIn($this->glass, $this->bandung, 10);
        $this->linkBundle();
    }

    /**
     * @return array<string, array{0: Closure(Product): void}>
     */
    public static function unpublished(): array
    {
        return [
            'hidden' => [static fn (Product $listing) => $listing->update(['is_visible' => false])],
            'not yet published' => [static fn (Product $listing) => $listing->update(['published_at' => now()->addWeek()])],
            'scheduled for later today' => [static fn (Product $listing) => $listing->update(['published_at' => now()->addHours(3)])],
        ];
    }

    /**
     * @param  Closure(Product): void  $unpublish
     */
    #[DataProvider('unpublished')]
    public function test_a_bundle_whose_part_the_store_does_not_show_is_not_sold(Closure $unpublish): void
    {
        $this->buyer();
        $this->checkoutOf([[$this->bundle, 1]]);
        $rows = InventoryHistory::query()->count();

        $unpublish($this->glasses);

        $this->assertSame([0], array_column($this->getJson('/api/v1/cart')->assertOk()->json('data.lines'), 'stock_left'), 'The cart calls it short.');
        $this->postJson('/api/v1/checkout/shipping-option', ['service_code' => (string) $this->courier->id])->assertStatus(422);
        $this->placeOrder()->assertStatus(422);
        $this->assertSame(0, Order::query()->count());
        $this->assertSame($rows, InventoryHistory::query()->count(), 'Nothing was reserved.');

        $this->buyer();
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->listing->id, 'variant_id' => $this->bundle->id, 'quantity' => 1])
            ->assertStatus(422);
    }

    /**
     * @param  Closure(Product): void  $unpublish
     */
    #[DataProvider('unpublished')]
    public function test_its_listing_shows_it_sold_out_without_naming_the_part(Closure $unpublish): void
    {
        $this->assertSame([20, 20], [$this->webStock(), $this->appStock()]);

        $unpublish($this->glasses);

        $this->assertSame([0, 0], [$this->webStock(), $this->appStock()]);
        $this->assertSame(0, $this->bundle->fresh()->stock);

        $app = $this->getJson('/api/v1/catalog/products/set-iphone-17')->assertOk();
        $this->assertStringNotContainsString('Glass Rahasia 18', (string) $app->getContent());
        $this->assertSame(
            [['name' => 'Case Clear', 'quantity' => 1], ['name' => 'Barang yang tidak tersedia', 'quantity' => 1]],
            collect($app->json('data.variants'))->firstWhere('id', $this->bundle->id)['bundle_items'],
        );
        $this->assertStringNotContainsString('Glass Rahasia 18', (string) $this->get('/shop/set-iphone-17')->assertOk()->getContent());
    }

    /**
     * @param  Closure(Product): void  $unpublish
     */
    #[DataProvider('unpublished')]
    public function test_an_order_placed_before_its_part_was_hidden_still_gives_the_part_back(Closure $unpublish): void
    {
        $order = $this->ordered([[$this->bundle, 2]]);
        $this->assertSame([8, 10], $this->own($this->glass));
        $unpublish($this->glasses);

        $this->postJson("/api/v1/orders/{$order->number}/cancel")->assertOk();

        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame([10, 10], $this->own($this->glass), 'Both glasses are back.');
        $this->assertSame([10, 10], $this->own($this->case));
    }

    /**
     * @param  Closure(Product): void  $unpublish
     */
    #[DataProvider('unpublished')]
    public function test_a_return_of_an_order_placed_before_its_part_was_hidden_restocks_the_part(Closure $unpublish): void
    {
        $order = $this->delivered($this->ordered([[$this->bundle, 2]]));
        $unpublish($this->glasses);

        resolve(ProcessReturnRequest::class)->restock(
            $this->approvedReturn($order, [[$order->items()->sole(), 2]]),
            User::factory()->create(),
        );

        $this->assertSame([10, 10], $this->own($this->glass));
        $this->assertSame([10, 10], $this->own($this->case));
    }

    /**
     * @param  Closure(Product): void  $unpublish
     */
    #[DataProvider('unpublished')]
    public function test_staff_still_move_an_order_whose_part_was_hidden_since(Closure $unpublish): void
    {
        $order = $this->ordered([[$this->bundle, 2]]);
        $unpublish($this->glasses);

        $this->staffMove()->handle($order, [$this->move($order, $this->bundle->id, 2)], User::factory()->create());

        $this->assertSame([10, 8], $this->own($this->glass), 'The two glasses now ship from Bandung.');
        $this->assertSame([10, 8], $this->own($this->case));
        $this->assertSame($this->bandung->id, (int) OrderShipment::query()->where('order_id', $order->id)->sole()->inventory_id);
    }

    /**
     * @param  Closure(Product): void  $unpublish
     */
    #[DataProvider('unpublished')]
    public function test_its_part_still_exists_but_is_no_part_a_buyer_can_be_sold(Closure $unpublish): void
    {
        $glass = StockRecipe::key($this->glass->getMorphClass(), $this->glass->id);
        $bundle = StockRecipe::key($this->bundle->getMorphClass(), $this->bundle->id);
        $recipes = StockRecipes::forModels([$this->bundle]);

        $unpublish($this->glasses);

        $this->assertSame([], StockLevels::sellable([$glass]));
        $this->assertSame([$glass => true], StockLevels::existing([$glass]));
        $this->assertSame([$bundle => true], StockLevels::incomplete($recipes));
        $this->assertSame([$bundle => 0], StockLevels::totals($recipes));
    }

    /**
     * The glass is no part a buyer can be sold, but it is still 20 glasses
     * (10 in each warehouse): read beside its bundle, as the product list and
     * the Bundle page read them, it counts them all and the bundle none.
     *
     * @param  Closure(Product): void  $unpublish
     */
    #[DataProvider('unpublished')]
    public function test_its_part_read_beside_the_bundle_keeps_its_own_stock(Closure $unpublish): void
    {
        $unpublish($this->glasses);

        $skus = ProductVariant::query()->whereKey([$this->glass->id, $this->bundle->id])->get();
        ProductVariant::loadCurrentStock($skus);
        $total = [$skus->find($this->glass->id)->stock, $skus->find($this->bundle->id)->stock];
        ProductVariant::loadStockForInventory($skus, $this->cirebon->id);
        $cirebon = [$skus->find($this->glass->id)->stock, $skus->find($this->bundle->id)->stock];

        $this->assertSame([[20, 0], [10, 0]], [$total, $cirebon]);
        $this->assertSame([20, 0], [$this->glass->fresh()->stock, $this->bundle->fresh()->stock]);
    }

    /**
     * The product page is cached for a minute, but what it says about stock
     * and parts is read when it is served: a part published after the page
     * was cached is sold and named at once, on the web as in the app.
     */
    public function test_a_cached_page_names_a_part_published_since(): void
    {
        $this->glasses->update(['published_at' => now()->addSeconds(10)]);
        config(['cache.default' => 'database', 'cache.stores.database.connection' => config('database.default'), 'cache.serializable_classes' => false]);
        $this->app['env'] = 'catalog-cache';
        $unavailable = [['name' => 'Case Clear', 'quantity' => 1], ['name' => BuyerBundleItems::UNAVAILABLE, 'quantity' => 1]];

        $this->assertSame([[0, $unavailable], [0, $unavailable]], [$this->webBundle(), $this->appBundle()]);

        $this->travel(11)->seconds();
        [$stock, $parts] = $this->appBundle();

        $this->assertSame([20, [['name' => 'Case Clear', 'quantity' => 1], ['name' => 'Glass Rahasia 18 / Tempered Glass', 'quantity' => 1]]], [$stock, $parts]);
        $this->assertSame([$stock, $parts], $this->webBundle(), 'The page cached before the part was published names it.');
    }

    private function webStock(): int
    {
        $stock = null;

        $this->get('/shop/set-iphone-17')->assertOk()->assertInertia(function (AssertableInertia $page) use (&$stock): void {
            $stock = collect($page->toArray()['props']['product']['variants'])->firstWhere('id', $this->bundle->id)['stock'];
        });

        return (int) $stock;
    }

    /** @return array{0: int, 1: mixed} The bundle's stock and parts as the product page shows them, served from the catalogue cache once stored */
    private function webBundle(): array
    {
        $this->app->forgetInstance(CatalogCache::class);
        $bundle = collect($this->get('/shop/set-iphone-17')->assertOk()->inertiaProps('product.variants'))->firstWhere('id', $this->bundle->id);

        return [(int) $bundle['stock'], $bundle['bundle_items']];
    }

    /** @return array{0: int, 1: mixed} */
    private function appBundle(): array
    {
        $bundle = collect($this->getJson('/api/v1/catalog/products/set-iphone-17')->assertOk()->json('data.variants'))->firstWhere('id', $this->bundle->id);

        return [(int) $bundle['stock'], $bundle['bundle_items']];
    }

    private function appStock(): int
    {
        return (int) collect($this->getJson('/api/v1/catalog/products/set-iphone-17')->assertOk()->json('data.variants'))->firstWhere('id', $this->bundle->id)['stock'];
    }
}
