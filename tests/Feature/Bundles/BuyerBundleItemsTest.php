<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Product\SaveBundle;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Tests\TestCase;

/**
 * What a buyer reads inside a bundle: the web product and order pages and the
 * JSON the phone app reads, each as `bundle_items` (name and units only).
 */
final class BuyerBundleItemsTest extends TestCase
{
    use RefreshDatabase;

    private const CONTENTS = [['name' => 'Case Clear', 'quantity' => 1], ['name' => 'Tempered Glass Anti Gores', 'quantity' => 2]];

    private Product $listing;

    private ProductVariant $bundle;

    private ProductVariant $case;

    private ProductVariant $alias;

    private Product $glass;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->listing = Product::factory()->create([
            'name' => 'Set iPhone 17 Pro Max', 'slug' => 'set-iphone-17', 'type' => ProductType::Variant,
            'is_visible' => true, 'published_at' => now()->subDay(),
        ]);
        $this->bundle = ProductVariant::query()->create(['product_id' => $this->listing->id, 'name' => 'Bundle Case + TG', 'sku' => 'SET-10']);
        $this->case = ProductVariant::query()->create(['product_id' => $this->listing->id, 'name' => 'Case Clear', 'sku' => 'SET-19']);
        $this->alias = ProductVariant::query()->create(['product_id' => $this->listing->id, 'name' => 'Case Clear (kode lama)', 'sku' => 'SET-19B']);
        $this->glass = Product::factory()->standard()->create(['name' => 'Tempered Glass Anti Gores', 'sku' => 'TG-17']);

        resolve(SaveBundle::class)->handle($this->bundle, [
            ['type' => 'variant', 'id' => $this->case->id, 'quantity' => 1],
            ['type' => 'product', 'id' => $this->glass->id, 'quantity' => 2],
        ]);
        resolve(SaveBundle::class)->handle($this->alias, [['type' => 'variant', 'id' => $this->case->id, 'quantity' => 1]]);
    }

    public function test_the_web_product_page_lists_the_contents_of_each_bundle_variant(): void
    {
        $this->get(route('shop.product', $this->listing))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $product = $page->toArray()['props']['product'];
                $variants = collect($product['variants'])->keyBy('id');

                $this->assertSame(self::CONTENTS, $variants[$this->bundle->id]['bundle_items']);
                $this->assertNull($variants[$this->case->id]['bundle_items']);
                $this->assertNull($variants[$this->alias->id]['bundle_items']);
                $this->assertNull($product['bundle_items']);
            });
    }

    public function test_the_api_product_lists_the_contents_of_each_bundle_variant(): void
    {
        $response = $this->getJson('/api/v1/catalog/products/set-iphone-17')->assertOk();
        $variants = collect($response->json('data.variants'))->keyBy('id');

        $this->assertSame(self::CONTENTS, $variants[$this->bundle->id]['bundle_items']);
        $this->assertNull($variants[$this->case->id]['bundle_items']);
        $this->assertNull($variants[$this->alias->id]['bundle_items']);
        $this->assertNull($response->json('data.bundle_items'));
        $this->assertStringNotContainsString('TG-17', (string) $response->getContent());
    }

    public function test_a_product_without_variants_carries_its_own_contents(): void
    {
        $set = Product::factory()->standard()->create([
            'name' => 'Paket Pengisi Daya', 'slug' => 'paket-pengisi-daya', 'sku' => 'PKT-1',
            'is_visible' => true, 'published_at' => now()->subDay(),
        ]);
        $plain = Product::factory()->standard()->create([
            'name' => 'Kabel USB-C', 'slug' => 'kabel-usb-c', 'is_visible' => true, 'published_at' => now()->subDay(),
        ]);
        resolve(SaveBundle::class)->handle($set, [
            ['type' => 'product', 'id' => $this->glass->id, 'quantity' => 2],
            ['type' => 'variant', 'id' => $this->case->id, 'quantity' => 1],
        ]);
        $expected = [['name' => 'Tempered Glass Anti Gores', 'quantity' => 2], ['name' => 'Set iPhone 17 Pro Max / Case Clear', 'quantity' => 1]];

        $this->get(route('shop.product', $set))
            ->assertInertia(fn (Assert $page) => $page->where('product.bundle_items', $expected));
        $this->getJson('/api/v1/catalog/products/paket-pengisi-daya')->assertJsonPath('data.bundle_items', $expected);
        $this->get(route('shop.product', $plain))
            ->assertInertia(fn (Assert $page) => $page->where('product.bundle_items', null));
        $this->getJson('/api/v1/catalog/products/kabel-usb-c')->assertJsonPath('data.bundle_items', null);
    }

    public function test_product_queries_do_not_grow_with_the_number_of_bundle_variants(): void
    {
        $few = $this->productQueries();

        foreach (range(1, 6) as $n) {
            $more = ProductVariant::query()->create(['product_id' => $this->listing->id, 'name' => "Bundle {$n}", 'sku' => "SET-B{$n}"]);
            resolve(SaveBundle::class)->handle($more, [
                ['type' => 'variant', 'id' => $this->case->id, 'quantity' => $n],
                ['type' => 'product', 'id' => Product::factory()->standard()->create()->id, 'quantity' => 1],
            ]);
        }

        $this->assertSame($few, $this->productQueries());
    }

    public function test_an_order_shows_the_contents_it_was_sold_with_on_web_and_in_the_api(): void
    {
        [$customer, $order, $items] = $this->soldOrder();
        // Staff change the bundle after the sale: the order keeps what it took.
        resolve(SaveBundle::class)->handle($this->bundle, [['type' => 'product', 'id' => $this->glass->id, 'quantity' => 3]]);

        $this->actingAs($customer)->get(route('account.orders.show', $order))
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($items): void {
                $shown = collect($page->toArray()['props']['order']['items'])->keyBy('id');

                $this->assertSame(self::CONTENTS, $shown[$items['bundle']->id]['bundle_items']);
                $this->assertNull($shown[$items['plain']->id]['bundle_items']);
                $this->assertNull($shown[$items['alias']->id]['bundle_items']);
            });

        Sanctum::actingAs($customer);
        $response = $this->getJson('/api/v1/orders/'.$order->number)->assertOk();
        $shown = collect($response->json('data.items'))->keyBy('id');

        $this->assertSame(self::CONTENTS, $shown[$items['bundle']->id]['bundle_items']);
        $this->assertNull($shown[$items['plain']->id]['bundle_items']);
        $this->assertNull($shown[$items['alias']->id]['bundle_items']);
    }

    public function test_an_item_sold_before_its_sku_became_a_bundle_shows_no_contents(): void
    {
        [$customer, $order, $items] = $this->soldOrder(withComponentRows: false);

        Sanctum::actingAs($customer);
        $shown = collect($this->getJson('/api/v1/orders/'.$order->number)->assertOk()->json('data.items'))->keyBy('id');

        $this->assertNull($shown[$items['bundle']->id]['bundle_items']);
    }

    public function test_order_queries_do_not_grow_with_the_number_of_bundle_items(): void
    {
        [$customer, $order] = $this->soldOrder();
        $few = $this->orderQueries($customer, $order);

        foreach (range(1, 5) as $n) {
            $more = ProductVariant::query()->create(['product_id' => $this->listing->id, 'name' => "Bundle {$n}", 'sku' => "SET-B{$n}"]);
            $this->sell($order, $more, 1, [[$this->case, 1], [$this->glass, $n]]);
        }

        $this->assertSame($few, $this->orderQueries($customer, $order));
    }

    /** @return array{0: User, 1: Order, 2: array{bundle: OrderItem, plain: OrderItem, alias: OrderItem}} */
    private function soldOrder(bool $withComponentRows = true): array
    {
        $customer = User::factory()->create();
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
        ]);

        return [$customer, $order, [
            'bundle' => $this->sell($order, $this->bundle, 2, $withComponentRows ? [[$this->case, 1], [$this->glass, 2]] : []),
            'plain' => $this->sell($order, $this->case, 1, []),
            'alias' => $this->sell($order, $this->alias, 1, $withComponentRows ? [[$this->case, 1]] : []),
        ]];
    }

    /**
     * The order item and, as the stock core writes them, one stock row per
     * component naming the bundle it moved for.
     *
     * @param  list<array{0: Product|ProductVariant, 1: int}>  $components
     */
    private function sell(Order $order, ProductVariant $sku, int $units, array $components): OrderItem
    {
        $inventory = Inventory::query()->first() ?? Inventory::factory()->create();

        foreach ($components as [$component, $quantity]) {
            InventoryHistory::query()->forceCreate([
                'stockable_type' => $component->getMorphClass(), 'stockable_id' => $component->id, 'inventory_id' => $inventory->id,
                'quantity' => -$units * $quantity, 'bundle_units' => -$units, 'bundle_type' => $sku->getMorphClass(), 'bundle_id' => $sku->id,
                'reference_type' => $order->getMorphClass(), 'reference_id' => $order->id,
            ]);
        }

        return OrderItem::query()->create([
            'order_id' => $order->id,
            'name' => $sku->name,
            'sku' => $sku->sku,
            'product_type' => $sku->getMorphClass(),
            'product_id' => $sku->id,
            'quantity' => $units,
            'unit_price_amount' => 150000,
        ]);
    }

    /** @return array{web: int, api: int} */
    private function productQueries(): array
    {
        return [
            'web' => $this->countQueries(fn () => $this->get(route('shop.product', $this->listing))->assertOk()),
            'api' => $this->countQueries(fn () => $this->getJson('/api/v1/catalog/products/set-iphone-17')->assertOk()),
        ];
    }

    /** @return array{web: int, api: int} */
    private function orderQueries(User $customer, Order $order): array
    {
        $web = $this->countQueries(fn () => $this->actingAs($customer)->get(route('account.orders.show', $order))->assertOk());
        Sanctum::actingAs($customer);

        return ['web' => $web, 'api' => $this->countQueries(fn () => $this->getJson('/api/v1/orders/'.$order->number)->assertOk())];
    }

    private function countQueries(callable $request): int
    {
        Cache::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
