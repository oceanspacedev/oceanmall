<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "case magsafe" found nothing while "Case Hybrid MagSafe" was for sale: the words had to stand next
 * to each other as in the name (QA 2026-12-26), and the app looked at names only.
 */
final class ProductSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->product('Case Hybrid MagSafe iPhone 16', 'HYB-16', 'Zonix', 'Pelindung');
        $this->product('Case Silikon 100% Lembut', 'SIL_1', 'Lunaro', 'Pelindung');
        $this->product('Kabel Data USB-C', 'KBL-1', 'Zonix', 'Aksesori');
        $this->product('Case Baterai 1000 mAh', 'BAT-1', 'Lunaro', 'Aksesori');
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function searches(): iterable
    {
        yield 'words apart in the name' => ['case magsafe', ['HYB-16']];
        yield 'words in another order' => ['iphone  CASE', ['HYB-16']];
        yield 'words with a comma' => ['case, magsafe', ['HYB-16']];
        yield 'brand and name' => ['zonix kabel', ['KBL-1']];
        yield 'brand alone' => ['zonix', ['HYB-16', 'KBL-1']];
        yield 'category and name' => ['pelindung silikon', ['SIL_1']];
        yield 'sku' => ['kbl-1', ['KBL-1']];
        yield 'signs LIKE reads are plain text' => ['100% case', ['SIL_1']];
        yield 'an underscore is no wildcard' => ['kbl_1', []];
        yield 'every word must be found' => ['case samsung', []];
    }

    /** @param list<string> $expected */
    #[DataProvider('searches')]
    public function test_web_shop_and_app_find_the_same_products(string $text, array $expected): void
    {
        $ids = Product::query()->whereIn('sku', $expected)->pluck('id')->sort()->values()->all();

        foreach (['shop.search' => 'q', 'shop.index' => 'search'] as $route => $field) {
            $this->get(route($route, [$field => $text]))->assertOk()->assertInertia(
                fn ($page) => $page->where('products.data', fn ($rows): bool => collect($rows)->pluck('id')->sort()->values()->all() === $ids),
            );
        }

        $found = $this->getJson('/api/v1/catalog/search?'.http_build_query(['q' => $text]))->assertOk()->json('data.*.id');
        $this->assertEqualsCanonicalizing($ids, $found);
    }

    public function test_the_closest_name_comes_first(): void
    {
        $this->product('Tas Magsafe untuk Case', 'TAS-1', 'Lunaro', 'Aksesori');
        $this->product('Alas Meja', 'ALAS-1', 'Case Magsafe Studio', 'Aksesori');
        $this->product('Ultra Case Magsafe', 'ULT-1', 'Lunaro', 'Pelindung');

        $this->get(route('shop.search', ['q' => 'case magsafe']))->assertOk()->assertInertia(
            fn ($page) => $page->where('products.data', fn ($rows): bool => collect($rows)->pluck('name')->all() === [
                'Ultra Case Magsafe', 'Case Hybrid MagSafe iPhone 16', 'Tas Magsafe untuk Case', 'Alas Meja',
            ]),
        );
    }

    private function product(string $name, string $sku, string $brand, string $category): void
    {
        $product = Product::factory()->standard()->create([
            'name' => $name,
            'sku' => $sku,
            'published_at' => now()->subDay(),
            'brand_id' => (Brand::query()->where('name', $brand)->first()
                ?? Brand::factory()->create(['name' => $brand, 'is_enabled' => true]))->id,
        ]);
        $product->categories()->attach(Category::query()->where('name', $category)->first()
            ?? Category::factory()->create(['name' => $category, 'is_enabled' => true]));
    }
}
