<?php

declare(strict_types=1);

namespace Tests\Feature\Shop;

use App\Models\Product;
use App\Support\SoldOut;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Shopper\Core\Models\Inventory;
use Tests\TestCase;

/**
 * A product nobody can order now says so on its card, on web and app, by the
 * rule of its own page.
 */
final class SoldOutCardTest extends TestCase
{
    use RefreshDatabase;

    private int $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sellInRupiah();
        $this->warehouse = Inventory::factory()->create(['is_default' => true])->id;
    }

    public function test_a_card_is_sold_out_when_nothing_of_the_product_can_be_ordered(): void
    {
        $empty = $this->product('Kosong');
        $sold = $this->product('Terjual', 3);
        $sold->decreaseStock($this->warehouse, 3);
        $stocked = $this->product('Ada', 1);
        $backorder = $this->product('Pesan dulu', 0, ['allow_backorder' => true]);
        $virtual = Product::factory()->virtual()->create(['published_at' => now()->subDay(), 'allow_backorder' => false]);

        $variable = Product::factory()->variant()->create(['name' => 'Bervarian', 'published_at' => now()->subDay(), 'allow_backorder' => false]);
        $red = $variable->variants()->create(['name' => 'Merah', 'allow_backorder' => false]);
        $variable->variants()->create(['name' => 'Biru', 'allow_backorder' => false]);

        $products = [$empty, $sold, $stocked, $backorder, $virtual, $variable];
        $this->assertSame(
            [$empty->id => true, $sold->id => true, $stocked->id => false, $backorder->id => false, $virtual->id => false, $variable->id => true],
            $this->ordered(SoldOut::among($products), $products),
        );

        $red->mutateStock($this->warehouse, 1);
        $this->assertFalse(SoldOut::among([$variable])[$variable->id], 'One variant in stock can be ordered.');
        $this->assertSame([], SoldOut::among([]));
    }

    public function test_the_web_catalogue_and_the_app_catalogue_carry_the_flag(): void
    {
        $empty = $this->product('Kosong');
        $stocked = $this->product('Ada', 2);

        $web = collect($this->get('/shop')->assertOk()->inertiaProps('products.data'))->pluck('sold_out', 'id')->all();
        $app = collect($this->getJson('/api/v1/catalog/products')->assertOk()->json('data'))->pluck('sold_out', 'id')->all();

        foreach ([$web, $app] as $flags) {
            $this->assertTrue($flags[$empty->id]);
            $this->assertFalse($flags[$stocked->id]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(string $name, int $stock = 0, array $attributes = []): Product
    {
        $product = Product::factory()->standard()->create(['name' => $name, 'published_at' => now()->subDay(), 'allow_backorder' => false, ...$attributes]);

        if ($stock > 0) {
            $product->mutateStock($this->warehouse, $stock);
        }

        return $product;
    }

    /**
     * @param  array<int, bool>  $flags
     * @param  list<Product>  $products
     * @return array<int, bool>
     */
    private function ordered(array $flags, array $products): array
    {
        return collect($products)->mapWithKeys(static fn (Product $product): array => [$product->id => $flags[$product->id]])->all();
    }
}
