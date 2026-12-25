<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\Setting;
use Tests\TestCase;

final class StorefrontSeoTest extends TestCase
{
    use RefreshDatabase;

    private function pricedProduct(array $attributes, int $amount, int $stock): Product
    {
        $currency = Currency::query()->where('code', 'IDR')->first()
            ?? Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => '1.234']);
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id, 'display_name' => 'Currency', 'locked' => true]);
        $product = Product::factory()->standard()->create($attributes + ['published_at' => now()->subDay()]);
        Price::query()->create([
            'priceable_type' => $product->getMorphClass(),
            'priceable_id' => $product->id,
            'amount' => $amount,
            'currency_id' => $currency->id,
        ]);
        if ($stock > 0) {
            $product->mutateStock(Inventory::factory()->create(['is_default' => true])->id, $stock);
        }

        return $product;
    }

    /** @return array<string, mixed> */
    private function jsonLd(TestResponse $response): array
    {
        preg_match('~<script type="application/ld\+json">(.*?)</script>~s', (string) $response->getContent(), $match);
        $this->assertNotEmpty($match, 'No JSON-LD in the server HTML.');

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_product_page_server_html_carries_seo_open_graph_and_product_json_ld(): void
    {
        $disk = (string) config('shopper.media.storage.disk_name', 'public');
        Storage::fake($disk);
        $product = $this->pricedProduct([
            'name' => 'Kabel Data 4 in 1',
            'slug' => 'kabel-data-4-in-1',
            'sku' => 'KBL-41',
            'seo_title' => 'Kabel Data 4 in 1 240W',
            'seo_description' => 'Beli Kabel Data 4 in 1 resmi di OceanMall.',
        ], amount: 149_000, stock: 3);
        $product->addMedia(UploadedFile::fake()->image('kabel.png'))
            ->toMediaCollection((string) config('shopper.media.storage.thumbnail_collection', 'thumbnail'), $disk);
        $url = url('/shop/kabel-data-4-in-1');

        $response = $this->get($url)->assertOk();

        $response->assertSee('<title>Kabel Data 4 in 1 240W - '.config('app.name').'</title>', false)
            ->assertSee('<meta name="description" content="Beli Kabel Data 4 in 1 resmi di OceanMall.">', false)
            ->assertSee('<link rel="canonical" href="'.$url.'">', false)
            ->assertSee('<meta property="og:type" content="product">', false)
            ->assertSee('<meta property="og:image" content="'.url((string) $product->fresh()->thumbnail).'">', false)
            ->assertSee('<meta property="product:price:amount" content="149000">', false)
            ->assertSee('<meta property="product:price:currency" content="IDR">', false);

        $ld = $this->jsonLd($response);
        $this->assertSame('Product', $ld['@type']);
        $this->assertSame('Kabel Data 4 in 1', $ld['name']);
        $this->assertSame('KBL-41', $ld['sku']);
        $this->assertSame([
            '@type' => 'Offer',
            'url' => $url,
            'priceCurrency' => 'IDR',
            'price' => 149000,
            'availability' => 'https://schema.org/InStock',
        ], $ld['offers']);
    }

    public function test_sold_out_product_is_out_of_stock_and_description_falls_back_to_the_product_text(): void
    {
        $this->pricedProduct([
            'name' => 'Powerbank',
            'slug' => 'powerbank',
            'description' => '<p>Powerbank <strong>10.000 mAh</strong> &amp; fast charging.</p>',
        ], amount: 250_000, stock: 0);

        $response = $this->get('/shop/powerbank')->assertOk()
            ->assertSee('<meta name="description" content="Powerbank 10.000 mAh &amp; fast charging.">', false);

        $this->assertSame('https://schema.org/OutOfStock', $this->jsonLd($response)['offers']['availability']);
    }

    public function test_category_page_server_html_uses_the_category_seo_fields(): void
    {
        Category::query()->create([
            'name' => 'Aksesoris HP',
            'slug' => 'aksesoris-hp',
            'is_enabled' => true,
            'seo_title' => 'Aksesoris HP Original',
            'seo_description' => 'Casing, kabel dan charger original.',
        ]);

        $this->get('/categories/aksesoris-hp')
            ->assertOk()
            ->assertSee('<title>Aksesoris HP Original - '.config('app.name').'</title>', false)
            ->assertSee('<meta name="description" content="Casing, kabel dan charger original.">', false)
            ->assertSee('<link rel="canonical" href="'.url('/categories/aksesoris-hp').'">', false)
            ->assertSee('<meta property="og:type" content="website">', false);
    }

    public function test_sitemap_lists_published_products_and_enabled_categories_only(): void
    {
        $this->travelTo(now()->setTime(8, 0));
        Product::factory()->standard()->create(['slug' => 'nanti-siang', 'published_at' => now()->addHours(4)]);
        Product::factory()->standard()->create(['slug' => 'terbit', 'published_at' => now()->subDay()]);
        Product::factory()->standard()->create(['slug' => 'draf', 'published_at' => now()->addWeek()]);
        Product::factory()->standard()->create(['slug' => 'tersembunyi', 'is_visible' => false, 'published_at' => now()->subDay()]);
        Category::query()->create(['name' => 'Aktif', 'slug' => 'aktif', 'is_enabled' => true]);
        Category::query()->create(['name' => 'Mati', 'slug' => 'mati', 'is_enabled' => false]);

        $response = $this->get('/sitemap.xml')->assertOk();

        $this->assertStringStartsWith('application/xml', (string) $response->headers->get('Content-Type'));
        $xml = simplexml_load_string((string) $response->getContent());
        $this->assertNotFalse($xml, 'sitemap.xml is not well-formed XML.');
        $locs = array_map('strval', $xml->xpath('//*[local-name()="loc"]'));

        $this->assertContains(url('/shop/terbit'), $locs);
        $this->assertContains(url('/categories/aktif'), $locs);
        $this->assertNotContains(url('/shop/draf'), $locs);
        $this->assertNotContains(url('/shop/nanti-siang'), $locs);
        $this->get('/shop/nanti-siang')->assertNotFound();
        $this->assertNotContains(url('/shop/tersembunyi'), $locs);
        $this->assertNotContains(url('/categories/mati'), $locs);
    }

    public function test_the_home_page_and_the_catalogue_describe_themselves_and_a_filtered_list_points_to_the_catalogue(): void
    {
        $this->sellInRupiah();

        $home = $this->get('/')->assertOk()->assertSee('<title>Belanja online - ', false);
        $this->assertMatchesRegularExpression('~<meta name="description" content="Belanja online di [^"]{40,}">~', (string) $home->getContent());
        $home->assertSee('<link rel="canonical" href="'.route('home').'">', false);

        $this->get('/shop?promo=1&sort=name')->assertOk()
            ->assertSee('<meta name="description" content="Katalog ', false)
            ->assertSee('<link rel="canonical" href="'.route('shop.index').'">', false);
    }
}
