<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use RuntimeException;
use Shopper\Actions\Store\InitialQuantityInventory;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Price;
use Shopper\Core\Models\ProductVariant;
use Shopper\Core\Models\Setting;
use Tests\TestCase;

/**
 * A stock quantity above what the integer columns hold is refused in its field
 * instead of failing with a 500, and a product that cannot be created whole is
 * not created at all.
 */
final class StockQuantityLimitTest extends TestCase
{
    use RefreshDatabase;

    private const string HUGE = '99999999999999';

    private User $admin;

    private Inventory $inventory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        $idr = $this->sellInRupiah();
        Setting::query()->updateOrCreate(['key' => 'currencies'], ['value' => [$idr->id]]);
        Cache::forget('shopper-setting.currencies');
        $this->inventory = Inventory::factory()->create(['is_default' => true]);
        $this->admin = User::factory()->create();
        $this->admin->assignRole(config('shopper.admin.roles.admin'));
    }

    public function test_the_product_wizard_refuses_a_stock_above_the_integer_range_and_creates_nothing(): void
    {
        $this->wizard('Kabel Raksasa')
            ->set('data.quantity', self::HUGE)
            ->call('store')
            ->assertHasErrors(['data.quantity' => 'max']);

        $this->assertSame(0, Product::query()->count());
    }

    public function test_the_product_wizard_refuses_a_safety_stock_above_the_integer_range(): void
    {
        $this->wizard('Kabel Aman')
            ->set('data.security_stock', self::HUGE)
            ->call('store')
            ->assertHasErrors(['data.security_stock' => 'max']);

        $this->assertSame(0, Product::query()->count());
    }

    public function test_a_product_whose_stock_cannot_be_written_is_not_left_behind(): void
    {
        $this->app->bind(InitialQuantityInventory::class, static fn (): object => new class
        {
            public function __invoke(): void
            {
                throw new RuntimeException('stock insert failed');
            }
        });

        try {
            $this->wizard('Kabel Setengah')->set('data.quantity', '5')->call('store');
            $this->fail('The stock failure did not reach the wizard.');
        } catch (RuntimeException $e) {
            $this->assertSame('stock insert failed', $e->getMessage());
        }

        $this->assertSame(0, Product::query()->count());
    }

    public function test_the_product_wizard_still_creates_a_product_with_its_stock(): void
    {
        $this->wizard('Kabel Biasa')
            ->set('data.quantity', '5')
            ->call('store')
            ->assertHasNoErrors();

        $product = Product::query()->where('name', 'Kabel Biasa')->sole();
        $this->assertSame(5, $product->stockInventory($this->inventory->id));
    }

    public function test_a_stock_adjustment_above_the_integer_range_is_refused(): void
    {
        $product = Product::factory()->create();

        Livewire::actingAs($this->admin)
            ->test('shopper-products.form.inventory', ['product' => $product])
            ->callTableAction('stock', data: ['inventory' => $this->inventory->id, 'quantity' => self::HUGE, 'reason' => 'Stock opname'])
            ->assertHasTableActionErrors(['quantity' => 'max']);

        $this->assertSame(0, InventoryHistory::query()->count());
    }

    public function test_the_product_safety_stock_above_the_integer_range_is_refused(): void
    {
        $product = Product::factory()->create(['security_stock' => 2]);

        Livewire::actingAs($this->admin)
            ->test('shopper-products.form.inventory', ['product' => $product])
            ->set('data.security_stock', self::HUGE)
            ->call('store')
            ->assertHasErrors(['data.security_stock' => 'max']);

        $this->assertSame(2, (int) $product->refresh()->security_stock);
    }

    public function test_a_variant_stock_adjustment_above_the_integer_range_is_refused(): void
    {
        $variant = ProductVariant::factory()->create(['product_id' => Product::factory()->create()->id]);

        Livewire::actingAs($this->admin)
            ->test('shopper-products.variant-stock', ['variant' => $variant])
            ->callAction('stock', data: ['inventory' => $this->inventory->id, 'quantity' => self::HUGE, 'reason' => 'Stock opname'])
            ->assertHasActionErrors(['quantity' => 'max']);

        $this->assertSame(0, InventoryHistory::query()->count());
    }

    public function test_a_new_variant_with_a_stock_above_the_integer_range_is_refused(): void
    {
        $product = Product::factory()->create(['type' => ProductType::Variant]);

        Livewire::actingAs($this->admin)
            ->test('shopper-slide-overs.add-variant', ['product' => $product])
            ->set('data.name', 'Ukuran XL')
            ->set('data.sku', 'XL-001')
            ->set('data.quantity', self::HUGE)
            ->call('save')
            ->assertHasErrors(['data.quantity' => 'max']);

        $this->assertSame(0, ProductVariant::query()->count());
    }

    public function test_generated_variants_refuse_a_stock_above_the_integer_range(): void
    {
        $product = Product::factory()->create(['type' => ProductType::Variant]);

        Livewire::actingAs($this->admin)
            ->test('shopper-slide-overs.generate-variants', ['product' => $product])
            ->set('variants', [$this->generated('Ukuran S', price: '120.000', stock: self::HUGE)])
            ->call('generate')
            ->assertHasErrors(['variants.0.stock' => 'max'])
            ->assertNotified('Ukuran S: Stok maksimal bernilai 2147483647.');

        $this->assertSame(0, ProductVariant::query()->count());
    }

    public function test_generated_variants_read_a_rupiah_price_written_the_indonesian_way(): void
    {
        $product = Product::factory()->create(['type' => ProductType::Variant]);

        Livewire::actingAs($this->admin)
            ->test('shopper-slide-overs.generate-variants', ['product' => $product])
            ->set('variants', [$this->generated('Ukuran L', price: '120.000', stock: '4')])
            ->call('generate')
            ->assertHasNoErrors();

        $variant = ProductVariant::query()->where('name', 'Ukuran L')->sole();
        $this->assertSame(120000, Price::query()->where('priceable_id', $variant->id)->where('priceable_type', $variant->getMorphClass())->value('amount'));
        $this->assertSame(4, $variant->stockInventory($this->inventory->id));
    }

    public function test_an_oversold_variant_does_not_stop_the_generator_and_keeps_its_stock(): void
    {
        $product = Product::factory()->create(['type' => ProductType::Variant]);
        $oversold = ProductVariant::factory()->create(['product_id' => $product->id, 'name' => 'Ukuran S', 'allow_backorder' => true]);
        $oversold->mutateStock($this->inventory->id, -3);
        $row = ['variant_id' => $oversold->id] + $this->generated('Ukuran S', price: '120.000', stock: '-3');

        $generator = Livewire::actingAs($this->admin)
            ->test('shopper-slide-overs.generate-variants', ['product' => $product]);

        $generator->set('variants', [$row, $this->generated('Ukuran M', price: '130.000', stock: '4')])
            ->call('generate')
            ->assertHasNoErrors();

        $this->assertSame(-3, $oversold->stockInventory($this->inventory->id));
        $this->assertSame(4, ProductVariant::query()->where('name', 'Ukuran M')->sole()->stockInventory($this->inventory->id));

        $generator->set('variants', [['stock' => '-4'] + $row])
            ->call('generate')
            ->assertHasErrors(['variants.0.stock' => 'min']);
    }

    public function test_a_new_generated_variant_cannot_start_below_zero(): void
    {
        $product = Product::factory()->create(['type' => ProductType::Variant]);

        Livewire::actingAs($this->admin)
            ->test('shopper-slide-overs.generate-variants', ['product' => $product])
            ->set('variants', [$this->generated('Ukuran S', price: '120.000', stock: '-1')])
            ->call('generate')
            ->assertHasErrors(['variants.0.stock' => 'min']);

        $this->assertSame(0, ProductVariant::query()->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function generated(string $name, string $price, string $stock): array
    {
        return ['key' => 'row-'.$name, 'variant_id' => null, 'name' => $name, 'sku' => null, 'price' => $price, 'stock' => $stock, 'values' => []];
    }

    private function wizard(string $name): Testable
    {
        return Livewire::actingAs($this->admin)
            ->test('shopper-slide-overs.add-product')
            ->set('data.type', ProductType::Standard->value)
            ->set('data.name', $name)
            ->set('data.slug', str($name)->slug()->toString());
    }
}
