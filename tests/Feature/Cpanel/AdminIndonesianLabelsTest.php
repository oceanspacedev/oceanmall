<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\ProductVariant;
use Tests\TestCase;

/** Staff read Indonesian labels in the admin, never stored codes, raw keys or English. */
final class AdminIndonesianLabelsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function shopperCoreFiles(): array
    {
        $root = dirname(__DIR__, 3).'/vendor/shopper/core/resources/lang/en';
        $files = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = substr($file->getPathname(), strlen($root) + 1);
            $files[$relative] = [$relative];
        }

        ksort($files);

        return $files;
    }

    #[DataProvider('shopperCoreFiles')]
    public function test_every_shopper_core_label_has_an_indonesian_text(string $relative): void
    {
        $idPath = base_path("lang/vendor/shopper-core/id/{$relative}");
        $this->assertFileExists($idPath);

        $english = array_keys(Arr::dot(require base_path("vendor/shopper/core/resources/lang/en/{$relative}")));
        $indonesian = array_keys(Arr::dot(require $idPath));

        $this->assertSame([], array_values(array_diff($english, $indonesian)), "Missing Indonesian keys in {$relative}");
    }

    public function test_the_discount_list_names_the_discount_type(): void
    {
        $this->configureShopperCpanel();
        $percentage = Discount::factory()->create(['type' => DiscountType::Percentage->value, 'value' => 10]);
        $fixed = Discount::factory()->create(['type' => DiscountType::FixedAmount->value, 'value' => 5000]);

        Livewire::actingAs($this->admin())
            ->test(config('shopper.components.discount.pages.discount-index'))
            ->assertTableColumnFormattedStateSet('type', 'Persentase', $percentage)
            ->assertTableColumnFormattedStateSet('type', 'Jumlah tetap', $fixed)
            ->assertDontSee('fixed_amount');
    }

    public function test_the_product_wizard_names_the_product_types_in_indonesian(): void
    {
        $this->configureShopperCpanel();

        Livewire::actingAs($this->admin())
            ->test('shopper-slide-overs.add-product')
            ->assertSee('Tipe')
            ->assertSee('Standar')
            ->assertSee('Produk yang dipasok dari pemasok lain.')
            ->assertDontSee('>Type<', escape: false)
            ->assertDontSee('A product sourced from another supplier.');
    }

    public function test_the_product_list_counts_variant_stock_in_indonesian(): void
    {
        $this->configureShopperCpanel();
        $product = Product::factory()->create(['name' => 'Kaos Bervarian']);
        ProductVariant::factory()->count(2)->create(['product_id' => $product->id]);

        Livewire::actingAs($this->admin())
            ->test(config('shopper.components.product.pages.product-index'))
            ->assertSee('tersedia di 2 varian')
            ->assertDontSee('in stock for');
    }

    public function test_the_team_page_does_not_pluralise_akun_in_english(): void
    {
        $this->configureShopperCpanel();
        $this->admin();

        Livewire::actingAs($this->admin())
            ->test(config('shopper.components.setting.pages.team-index'))
            ->assertSee('2')
            ->assertSee('Akun')
            ->assertDontSee('Akuns');
    }

    public function test_a_stock_adjustment_toast_is_a_sentence_not_a_translation_key(): void
    {
        $this->configureShopperCpanel();
        $inventory = Inventory::factory()->create(['is_default' => true]);
        $product = Product::factory()->create();

        Livewire::actingAs($this->admin())
            ->test('shopper-products.form.inventory', ['product' => $product])
            ->callTableAction('stock', data: ['inventory' => $inventory->id, 'quantity' => 3, 'reason' => 'Barang masuk PO'])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Stok berhasil diperbarui');

        $this->assertSame(3, $product->stockInventory($inventory->id));
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }
}
