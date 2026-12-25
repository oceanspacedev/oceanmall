<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\CatalogCache;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Shopper\Actions\Store\Product\SavePricingAction;
use Shopper\Core\Enum\FieldType;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Models\Attribute;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\Zone;
use Tests\TestCase;

final class CatalogPageCacheTest extends TestCase
{
    use RefreshDatabase;

    private const array PRICE_PATHS = [
        '/shop?sort=name' => 'products.data.1.variants.0.prices.0.amount',
        '/categories/cases' => 'products.data.0.variants.0.prices.0.amount',
        '/shop/colour' => 'product.variants.0.prices.0.amount',
    ];

    private Product $simple;

    private Product $variable;

    private ProductVariant $variant;

    private Category $category;

    private Inventory $inventory;

    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'database',
            'cache.stores.database.connection' => config('database.default'),
            'cache.serializable_classes' => false,
        ]);
        $this->app['env'] = 'catalog-cache';
        $this->beforeApplicationDestroyed(static fn () => Request::setTrustedHosts([]));

        $idr = $this->sellInRupiah();
        $this->inventory = Inventory::factory()->create([
            'is_default' => true,
            'country_id' => Country::factory()->create(['cca2' => 'ID', 'cca3' => 'IDN'])->id,
        ]);
        $this->category = Category::query()->create(['name' => 'Cases', 'slug' => 'cases', 'is_enabled' => true]);
        $brand = Brand::query()->create(['name' => 'Ocean', 'slug' => 'ocean', 'is_enabled' => true]);

        $this->simple = Product::factory()->standard()->create([
            'name' => 'Basic', 'slug' => 'basic', 'featured' => false, 'allow_backorder' => false,
        ]);
        $this->simple->prices()->create(['currency_id' => $idr->id, 'amount' => 10000]);
        $this->simple->mutateStock($this->inventory->id, 2);

        $this->variable = Product::factory()->variant()->create([
            'name' => 'Colour', 'slug' => 'colour', 'brand_id' => $brand->id, 'featured' => true, 'allow_backorder' => false,
        ]);
        $this->variable->categories()->attach($this->category);
        $this->variant = $this->variable->variants()->create(['name' => 'Blue', 'allow_backorder' => false]);
        $this->variant->prices()->create(['currency_id' => $idr->id, 'amount' => 20000, 'compare_amount' => 25000, 'cost_amount' => 12000]);
        $this->variant->mutateStock($this->inventory->id, 3);
        $colour = Attribute::factory()->create(['name' => 'Colour', 'slug' => 'colour', 'type' => FieldType::ColorPicker]);
        $this->variant->values()->attach($colour->values()->create(['key' => 'blue', 'value' => '#0000ff']));

        DB::listen(function (QueryExecuted $query): void {
            $this->queries[] = $query->sql;
        });
    }

    private function visit(string $url): TestResponse
    {
        // Separate requests must round-trip through the serializing store.
        $this->app->forgetInstance(CatalogCache::class);
        $this->queries = [];

        return $this->get($url)->assertOk();
    }

    private function reads(string $table): array
    {
        return array_filter($this->queries, static fn (string $sql): bool => str_contains($sql, 'from "'.shopper_table($table).'"'));
    }

    public function test_warm_pages_match_cold_and_uncached_props_without_hydrating_the_catalogue(): void
    {
        $author = User::factory()->create(['first_name' => 'Siti', 'last_name' => 'Aminah']);
        $this->variable->ratings()->create([
            'author_type' => $author->getMorphClass(), 'author_id' => $author->id,
            'rating' => 5, 'title' => 'Bagus', 'content' => 'Sangat puas', 'approved' => true,
        ]);
        $this->variable->relatedProducts()->attach($this->simple);

        foreach (['/shop', '/categories/cases', '/shop/colour', '/shop/basic'] as $url) {
            $this->app['env'] = 'testing';
            $uncached = $this->visit($url)->inertiaProps();
            $this->app['env'] = 'catalog-cache';
            $cold = $this->visit($url)->inertiaProps();
            $this->assertSame($uncached, $cold, $url);
            $this->assertNotEmpty($this->reads('prices'), $url);
            $detail = str_starts_with($url, '/shop/');
            // One query for the product shown, and one for all the cards of a list.
            $this->assertCount($url === '/shop/colour' ? 2 : 1, $this->reads('inventory_histories'), $url);

            $warm = $this->visit($url)->inertiaProps();
            $this->assertSame($cold, $warm, $url);
            $this->assertStringNotContainsString('cost_amount', (string) json_encode($warm), $url);
            $this->assertSame([], $this->reads('prices'), $url);
            $this->assertSame([], $this->reads('product_variants'), $url);
            $this->assertSame([], $this->reads('reviews'), $url);
            $this->assertCount($detail ? 1 : 0, $this->reads('products'), 'Only live slug binding on '.$url);
            $this->assertCount($detail ? 1 : 0, $this->reads('inventory_histories'), $url);

            if ($url === '/shop/colour') {
                $this->assertSame('Siti A.', $warm['reviews']['items'][0]['author_name']);
                $this->assertSame('#0000ff', $warm['variantOptions']['productOptions'][0]['values'][0]['value']);
            }
        }
    }

    public function test_price_and_publication_changes_are_visible_on_the_next_visit(): void
    {
        foreach (self::PRICE_PATHS as $url => $path) {
            $this->assertSame(20000, $this->visit($url)->inertiaProps($path));
        }

        $this->variant->prices()->firstOrFail()->update(['amount' => 21000]);
        foreach (self::PRICE_PATHS as $url => $path) {
            $this->assertSame(21000, $this->visit($url)->inertiaProps($path));
        }

        // Cpanel's price form saves Shopper's own Price model, not App\Models\Price.
        $currencyId = $this->variant->prices()->firstOrFail()->currency_id;
        resolve(SavePricingAction::class)([$currencyId => ['amount' => 22000]], $this->variant);
        foreach (self::PRICE_PATHS as $url => $path) {
            $this->assertSame(22000, $this->visit($url)->inertiaProps($path));
        }

        // Visitors keep the committed price until staff's transaction commits.
        DB::transaction(function (): void {
            $this->variant->prices()->firstOrFail()->update(['amount' => 23000]);
            foreach (self::PRICE_PATHS as $url => $path) {
                $this->assertSame(22000, $this->visit($url)->inertiaProps($path));
            }
        });
        foreach (self::PRICE_PATHS as $url => $path) {
            $this->assertSame(23000, $this->visit($url)->inertiaProps($path));
        }

        $this->variable->update(['is_visible' => false]);
        $this->assertSame(1, $this->visit('/shop?sort=name')->inertiaProps('products.total'));
        $this->assertSame(0, $this->visit('/categories/cases')->inertiaProps('products.total'));
        $this->get('/shop/colour')->assertNotFound();

        $this->category->update(['is_enabled' => false]);
        $this->get('/categories/cases')->assertNotFound();
    }

    public function test_live_stock_changes_the_variant_options_and_offer_on_a_hit(): void
    {
        $value = $this->variant->values()->firstOrFail();
        $matrix = "variantOptions.availabilityMatrix.{$value->attribute_id}.{$value->id}";
        $cold = $this->visit('/shop/colour');
        $this->assertTrue($cold->inertiaProps($matrix));
        $cold->assertSee('https://schema.org/InStock', false);

        $this->variant->decreaseStock($this->inventory->id, 3);
        $warm = $this->visit('/shop/colour');
        $this->assertSame([], $this->reads('prices'));
        foreach (['product.variants.0.stock', 'product.variants.0.real_stock', 'variantOptions.variantMap.0.stock'] as $path) {
            $this->assertSame(0, $warm->inertiaProps($path));
        }
        $this->assertFalse($warm->inertiaProps($matrix));
        $warm->assertSee('https://schema.org/OutOfStock', false);

        $this->visit('/shop/basic')->assertSee('https://schema.org/InStock', false);
        $this->simple->decreaseStock($this->inventory->id, 2);
        $warm = $this->visit('/shop/basic')->assertSee('https://schema.org/OutOfStock', false);
        $this->assertSame(0, $warm->inertiaProps('product.stock'));
        $this->assertSame(0, $warm->inertiaProps('product.real_stock'));
    }

    public function test_pagination_links_belong_to_the_current_visitor(): void
    {
        foreach (['/shop', '/categories/cases'] as $url) {
            $this->visit($url.'?utm_source=a');
            $products = $this->visit($url.'?utm_source=b')->inertiaProps('products');
            $this->assertSame([], $this->reads('prices'));
            $this->assertSame(url($url).'?utm_source=b&page=1', $products['first_page_url']);
            $this->assertSame($products['first_page_url'], $products['links'][1]['url']);
        }
    }

    public function test_the_current_host_is_used_for_canonical_and_colour_fallback_urls(): void
    {
        config(['filesystems.disks.catalog-images' => ['driver' => 'local']]);
        Storage::fake('catalog-images');
        $this->variable->addMedia(UploadedFile::fake()->image('phone.png'))
            ->toMediaCollection('thumbnail', 'catalog-images');
        $host = parse_url(config('app.url'), PHP_URL_HOST);
        $this->visit("https://one.{$host}/shop/colour");
        $warm = $this->visit("https://two.{$host}/shop/colour");
        $this->assertSame([], $this->reads('prices'));
        $warm->assertSee('<link rel="canonical" href="https://two.'.$host.'/shop/colour">', false);
        $warm->assertSee('<meta property="og:image" content="https://two.'.$host.'/', false);
        $this->assertStringStartsWith("https://two.{$host}/", $warm->inertiaProps('variantOptions.productOptions.0.values.0.image'));
    }

    public function test_currencies_have_separate_entries(): void
    {
        $usd = Currency::query()->where('code', 'USD')->first() ?? Currency::factory()->create(['code' => 'USD']);
        $indonesia = Zone::factory()->create(['currency_id' => $this->simple->prices()->firstOrFail()->currency_id, 'is_enabled' => true]);
        $indonesia->countries()->attach($this->inventory->country_id);
        $zone = Zone::factory()->create(['currency_id' => $usd->id, 'is_enabled' => true]);
        $zone->countries()->attach(Country::factory()->create(['cca2' => 'US', 'cca3' => 'USA']));
        $this->variant->prices()->create(['currency_id' => $usd->id, 'amount' => 499]);

        foreach (self::PRICE_PATHS as $url => $path) {
            $this->withSession(['zone_country_code' => 'ID']);
            $this->assertSame(20000, $this->visit($url)->inertiaProps($path));
            $this->withSession(['zone_country_code' => 'US']);
            $this->assertSame(499, $this->visit($url)->inertiaProps($path));
        }
    }

    public function test_only_the_buyer_can_review_a_cached_product(): void
    {
        $buyer = User::factory()->create();
        $order = Order::factory()->create(['customer_id' => $buyer->id, 'status' => OrderStatus::Completed]);
        $order->items()->create([
            'name' => $this->simple->name, 'quantity' => 1, 'unit_price_amount' => 10000,
            'product_type' => $this->simple->getMorphClass(), 'product_id' => $this->simple->id,
        ]);

        $this->assertFalse($this->visit('/shop/basic')->inertiaProps('canReview'));
        $this->actingAs($buyer);
        $this->assertTrue($this->visit('/shop/basic')->inertiaProps('canReview'));
        $this->assertSame([], $this->reads('prices'));
        $this->actingAsGuest();
        $this->assertFalse($this->visit('/shop/basic')->inertiaProps('canReview'));
        $this->assertSame([], $this->reads('prices'));
    }

    public function test_shop_filters_sort_and_page_each_select_their_own_cards(): void
    {
        $this->assertSame(2, $this->visit('/shop')->inertiaProps('products.total'));
        foreach (["category={$this->category->id}", "brand={$this->variable->brand_id}", 'featured=1', 'promo=1'] as $filter) {
            $url = '/shop?'.$filter;
            $this->assertSame(['colour'], array_column($this->visit($url)->inertiaProps('products.data'), 'slug'));
            $this->visit($url);
            $this->assertSame([], $this->reads('prices'), $url);
        }
        $this->assertSame('basic', $this->visit('/shop?sort=price_asc')->inertiaProps('products.data.0.slug'));
        $this->assertSame('colour', $this->visit('/shop?sort=price_desc')->inertiaProps('products.data.0.slug'));
        $this->assertSame([], $this->visit('/shop?page=2')->inertiaProps('products.data'));
    }

    public function test_shop_filters_take_a_slug_or_an_old_id_and_show_the_slug(): void
    {
        $brandId = $this->variable->brand_id;

        foreach ([
            'category=cases' => ['category', 'cases'],
            "category={$this->category->id}" => ['category', 'cases'],
            'brand=ocean' => ['brand', 'ocean'],
            "brand={$brandId}" => ['brand', 'ocean'],
        ] as $query => [$filter, $shown]) {
            $page = $this->visit('/shop?'.$query);
            $this->assertSame(['colour'], array_column($page->inertiaProps('products.data'), 'slug'), $query);
            $this->assertSame($shown, $page->inertiaProps('filters.'.$filter), $query);
            $this->visit('/shop?'.$query);
            $this->assertSame([], $this->reads('prices'), $query.' is cached');

            $api = $this->getJson('/api/v1/catalog/products?'.$query)->assertOk();
            $this->assertSame(['colour'], array_column($api->json('data'), 'slug'), 'API '.$query);
        }

        // A slug wins over an id when both name a brand.
        $numeric = Brand::query()->create(['name' => 'Numeric', 'slug' => (string) $brandId, 'is_enabled' => true]);
        $this->simple->update(['brand_id' => $numeric->id]);
        $this->assertSame(['basic'], array_column($this->visit("/shop?brand={$brandId}")->inertiaProps('products.data'), 'slug'));
        $this->assertSame(['basic'], array_column($this->getJson("/api/v1/catalog/products?brand={$brandId}")->json('data'), 'slug'));

        // A brand without a slug is shown by its id.
        $plain = DB::table(shopper_table('brands'))->insertGetId(['name' => 'Plain', 'slug' => null, 'is_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame((string) $plain, $this->visit("/shop?brand={$plain}")->inertiaProps('filters.brand'));
    }

    public function test_the_app_category_page_lists_the_products_of_its_category(): void
    {
        $page = $this->getJson('/api/v1/catalog/categories/cases')->assertOk();
        $this->assertSame(['colour'], array_column($page->json('data'), 'slug'));
        $this->assertSame(1, $page->json('meta.total'));
        $this->assertSame(['id' => $this->category->id, 'name' => 'Cases', 'slug' => 'cases'], $page->json('category'));
        // As the app asks: a GET without a body carries no JSON content type.
        $this->assertSame(['colour'], array_column($this->get('/api/v1/catalog/categories/cases', ['Accept' => 'application/json'])->assertOk()->json('data'), 'slug'));

        // The route names the category: a ?category= of the request does not replace it, and
        // neither does another category whose slug is this one's id.
        $other = Category::query()->create(['name' => 'Other', 'slug' => (string) $this->category->id, 'is_enabled' => true]);
        $this->simple->categories()->attach($other);
        foreach (['', '?category=nope', '?category='.$other->id, '?category[]=cases'] as $query) {
            $this->assertSame(['colour'], array_column($this->getJson('/api/v1/catalog/categories/cases'.$query)->assertOk()->json('data'), 'slug'), $query);
        }
        $this->assertSame(['basic'], array_column($this->getJson('/api/v1/catalog/categories/'.$other->slug)->assertOk()->json('data'), 'slug'));

        $this->getJson('/api/v1/catalog/categories/nope')->assertNotFound();
        $this->category->update(['is_enabled' => false]);
        $this->getJson('/api/v1/catalog/categories/cases')->assertNotFound();
    }

    public function test_unknown_and_malformed_filters_list_nothing_and_are_not_cached(): void
    {
        foreach (['brand=nope' => 'nope', 'category=nope' => 'nope', 'brand=999999' => '999999', 'brand[]=ocean' => null, 'category[]=cases' => null, 'brand[x]=1' => null, 'brand=%FF' => null, 'category=a%00b' => null] as $query => $shown) {
            $page = $this->visit('/shop?'.$query);
            $this->assertSame([], $page->inertiaProps('products.data'), $query);
            $this->assertSame($shown, $page->inertiaProps(str_starts_with($query, 'brand') ? 'filters.brand' : 'filters.category'), $query);
            $this->visit('/shop?'.$query);
            $this->assertNotEmpty($this->reads('products'), $query.' is not cached');

            $this->assertSame([], $this->getJson('/api/v1/catalog/products?'.$query)->assertOk()->json('data'), 'API '.$query);
        }
    }

    public function test_search_unknown_filters_and_deep_pages_are_not_cached(): void
    {
        foreach (['/shop?search=Basic', '/shop?category=999999', '/shop?brand=999999', '/shop?page=500', '/categories/cases?page=500'] as $url) {
            $this->visit($url);
            $this->visit($url);
            $this->assertNotEmpty($this->reads('products'), $url);
        }
    }
}
