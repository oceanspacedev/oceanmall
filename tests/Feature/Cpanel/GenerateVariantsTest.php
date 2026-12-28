<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\Price;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Shopper\Core\Enum\FieldType;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\Attribute;
use Shopper\Core\Models\AttributeProduct;
use Shopper\Core\Models\AttributeValue;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Setting;
use Tests\TestCase;

/** "Hasilkan varian" writes what staff changed and leaves the rest of the product's variants as they were. */
final class GenerateVariantsTest extends TestCase
{
    use RefreshDatabase;

    private Currency $rupiah;

    private Inventory $main;

    private Inventory $second;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        $this->rupiah = $this->sellInRupiah();
        $this->main = Inventory::factory()->create(['is_default' => true]);
        $this->second = Inventory::factory()->create(['is_default' => false]);
        $this->product = Product::factory()->create(['type' => ProductType::Variant, 'sku' => 'KBL']);
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));
        $this->actingAs($admin);
    }

    public function test_saving_without_a_change_leaves_prices_and_the_stock_of_every_warehouse(): void
    {
        $colour = $this->attribute('Warna');
        $black = $this->variant('Hitam', $this->option($colour, 'Hitam'));
        $black->mutateStock($this->main->id, 2);
        $black->mutateStock($this->second->id, 3);
        $black->prices()->create(['currency_id' => $this->rupiah->id, 'amount' => 100_000, 'compare_amount' => 120_000, 'cost_amount' => 55_000]);
        $dollar = Currency::factory()->create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'format' => '$1,234.56']);
        $white = $this->variant('Putih', $this->option($colour, 'Putih'));
        $white->prices()->create(['currency_id' => $dollar->id, 'amount' => 649]);

        $this->generator()->call('generate')->assertHasNoErrors();

        $this->assertSame([2, 3], [$black->stockInventory($this->main->id), $black->stockInventory($this->second->id)]);
        $this->assertSame([100_000, 120_000, 55_000], $this->rupiahPrice($black));
        $this->assertSame([$dollar->id], $white->prices()->pluck('currency_id')->all());
        $this->assertSame([$black->id, $white->id], $this->product->variants()->orderBy('id')->pluck('id')->all());
    }

    public function test_a_changed_price_name_and_sku_are_saved_beside_the_cost(): void
    {
        $black = $this->variant('Hitam', $this->option($this->attribute('Warna'), 'Hitam'));
        $black->prices()->create(['currency_id' => $this->rupiah->id, 'amount' => 100_000, 'compare_amount' => 120_000, 'cost_amount' => 55_000]);

        $this->generator()
            ->set('variants.0.price', '110.000')
            ->set('variants.0.name', 'Hitam Doff')
            ->set('variants.0.sku', 'KBL-DOFF')
            ->call('generate')
            ->assertHasNoErrors();

        $this->assertSame([110_000, 120_000, 55_000], $this->rupiahPrice($black));
        $this->assertSame(['Hitam Doff', 'KBL-DOFF'], [$black->refresh()->name, $black->sku]);
    }

    public function test_a_price_cannot_be_emptied_here(): void
    {
        $black = $this->variant('Hitam', $this->option($this->attribute('Warna'), 'Hitam'));
        $black->prices()->create(['currency_id' => $this->rupiah->id, 'amount' => 100_000]);

        $this->generator()->set('variants.0.price', '')->call('generate')->assertHasErrors(['variants.0.price' => 'required']);
    }

    public function test_a_variant_without_an_option_is_not_taken_for_a_new_one(): void
    {
        $colour = $this->attribute('Warna');
        $black = $this->variant('Hitam');
        $black->mutateStock($this->main->id, 5);
        $blue = $this->option($colour, 'Biru');

        $generator = $this->generator();
        $rows = collect($generator->get('variants'));
        $this->assertSame([null, $black->id], $rows->pluck('variant_id')->all());
        $this->assertSame(['Biru', 'Hitam'], $rows->pluck('name')->all());
        $generator->assertSee('Tidak cocok dengan atribut');

        $generator->call('generate')->assertHasNoErrors();

        $this->assertSame(5, $black->stockInventory($this->main->id));
        $this->assertCount(0, $black->values()->get());
        $this->assertSame([$blue->id], $this->product->variants()->where('name', 'Biru')->sole()->values->pluck('id')->all());
    }

    public function test_a_variant_without_an_option_takes_the_one_it_is_named_after(): void
    {
        $white = $this->variant('Putih');
        $white->mutateStock($this->second->id, 7);
        $colour = $this->attribute('Warna');
        $this->option($colour, 'Hitam');
        $option = $this->option($colour, 'Putih');

        $this->generator()->call('generate')->assertHasNoErrors();

        $this->assertSame(['Hitam', 'Putih'], $this->product->variants()->pluck('name')->sort()->values()->all());
        $this->assertSame([$option->id], $white->values()->get()->pluck('id')->all());
        $this->assertSame(7, $white->stockInventory($this->second->id));
    }

    public function test_only_a_row_staff_remove_deletes_its_variant(): void
    {
        $colour = $this->attribute('Warna');
        $black = $this->variant('Hitam', $this->option($colour, 'Hitam'));
        $white = $this->variant('Putih', $this->option($colour, 'Putih'));

        $generator = $this->generator();
        $row = collect($generator->get('variants'))->search(static fn (array $row): bool => $row['variant_id'] === $white->id);
        $generator->call('removeVariant', $row)->call('generate')->assertHasNoErrors();

        $this->assertSame([$black->id], $this->product->variants()->pluck('id')->all());
    }

    public function test_a_panel_opened_before_a_colleague_changed_the_variants_saves_nothing(): void
    {
        $colour = $this->attribute('Warna');
        $black = $this->variant('Hitam', $this->option($colour, 'Hitam'));
        $this->option($colour, 'Putih');
        $old = $this->generator();
        $large = $this->option($this->attribute('Ukuran'), 'L');
        $black->values()->attach($large->id);

        $old->set('variants.0.name', 'Lama')->call('generate')->assertNotified('Varian produk ini berubah sejak panel dibuka.');

        $this->assertSame(['Hitam'], $this->product->variants()->pluck('name')->all());
        $this->assertContains($large->id, $black->values()->get()->pluck('id')->all());
    }

    public function test_a_price_typed_in_the_former_store_currency_is_not_saved(): void
    {
        $black = $this->variant('Hitam', $this->option($this->attribute('Warna'), 'Hitam'));
        $black->prices()->create(['currency_id' => $this->rupiah->id, 'amount' => 100_000]);
        $dollar = Currency::factory()->create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'format' => '$1,234.56']);
        $black->prices()->create(['currency_id' => $dollar->id, 'amount' => 649]);
        $panel = $this->generator();

        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $dollar->id]);
        Cache::forget('shopper-setting.default_currency_id');
        Cache::forget('shopper-setting.default_currency');
        $panel->call('generate')->assertNotified('Varian produk ini berubah sejak panel dibuka.');

        $this->assertSame([100_000, 649], $black->prices()->orderBy('id')->pluck('amount')->all());
    }

    public function test_the_options_of_a_variant_are_not_taken_from_the_browser(): void
    {
        $option = $this->option($this->attribute('Warna'), 'Hitam');
        $black = $this->variant('Hitam', $option);

        $this->generator()->set('variants.0.values', [])->call('generate')->assertHasNoErrors();

        $this->assertSame([$option->id], $black->values()->get()->pluck('id')->all());
    }

    public function test_two_variants_can_trade_their_codes(): void
    {
        $colour = $this->attribute('Warna');
        $black = $this->variant('Hitam', $this->option($colour, 'Hitam'));
        $white = $this->variant('Putih', $this->option($colour, 'Putih'));

        $this->generator()
            ->set('variants.0.sku', 'KBL-PUTIH')
            ->set('variants.1.sku', 'KBL-HITAM')
            ->call('generate')
            ->assertHasNoErrors();

        $this->assertSame(['KBL-PUTIH', 'KBL-HITAM'], [$black->refresh()->sku, $white->refresh()->sku]);
    }

    public function test_an_added_attribute_keeps_the_variants_there_were(): void
    {
        $black = $this->variant('Hitam', $this->option($this->attribute('Warna'), 'Hitam'));
        $black->mutateStock($this->second->id, 4);
        $size = $this->attribute('Ukuran');
        $this->option($size, 'S');
        $this->option($size, 'M');

        $this->generator()->call('generate')->assertHasNoErrors();

        $this->assertSame(4, $black->stockInventory($this->second->id));
        $this->assertSame(['Hitam / M', 'Hitam / S'], $this->product->variants()->pluck('name')->sort()->values()->all());
        $this->assertCount(2, $black->values()->get());
    }

    public function test_two_variants_cannot_share_a_code(): void
    {
        $colour = $this->attribute('Warna');
        $this->option($colour, 'Hitam');
        $this->option($colour, 'Putih');

        $this->generator()->set('variants.1.sku', 'kbl-hitam')->call('generate')->assertHasErrors(['variants.1.sku' => 'distinct']);

        $this->assertSame(0, $this->product->variants()->count());
    }

    private function generator(): Testable
    {
        return Livewire::test('shopper-slide-overs.generate-variants', ['product' => $this->product->refresh()]);
    }

    private function attribute(string $name): Attribute
    {
        return Attribute::factory()->create(['name' => $name, 'type' => FieldType::Select, 'is_enabled' => true]);
    }

    private function option(Attribute $attribute, string $value): AttributeValue
    {
        $option = AttributeValue::factory()->create(['attribute_id' => $attribute->id, 'value' => $value, 'key' => mb_strtolower($value)]);
        AttributeProduct::query()->create(['product_id' => $this->product->id, 'attribute_id' => $attribute->id, 'attribute_value_id' => $option->id]);

        return $option;
    }

    private function variant(string $name, ?AttributeValue $option = null): ProductVariant
    {
        $variant = ProductVariant::factory()->create(['product_id' => $this->product->id, 'name' => $name, 'sku' => 'KBL-'.mb_strtoupper($name)]);
        $variant->values()->attach($option?->id === null ? [] : [$option->id]);

        return $variant;
    }

    /** @return list<int|null> */
    private function rupiahPrice(ProductVariant $variant): array
    {
        /** @var Price $price */
        $price = $variant->prices()->where('currency_id', $this->rupiah->id)->sole();

        return [$price->amount, $price->compare_amount, $price->cost_amount];
    }
}
