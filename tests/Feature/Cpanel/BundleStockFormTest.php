<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Actions\Product\SaveBundle;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\InventoryHistory;
use Tests\TestCase;

/**
 * A bundle SKU's stock follows its contents: its stock forms offer no stock
 * change, say what it consists of and link to the Bundle page, and refuse a
 * change sent all the same.
 */
final class BundleStockFormTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Inventory $inventory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        $this->inventory = Inventory::factory()->create(['is_default' => true]);
        $this->admin = User::factory()->create()->assignRole(config('shopper.admin.roles.admin'));
    }

    public function test_a_bundle_variant_names_its_contents_instead_of_offering_a_stock_change(): void
    {
        [$bundle, $case, $glass] = $this->iphoneSet();
        resolve(SaveBundle::class)->handle($bundle, [
            ['type' => 'variant', 'id' => $case->id, 'quantity' => 1],
            ['type' => 'variant', 'id' => $glass->id, 'quantity' => 2],
        ]);

        Livewire::actingAs($this->admin)
            ->test('shopper-products.variant-stock', ['variant' => $bundle])
            ->assertActionHidden('stock')
            ->assertDontSeeHtml("mountAction('stock')")
            ->assertSee('Stok SKU ini mengikuti isinya: 1 × Case Clear, 2 × TG Clear.')
            ->assertSee('Ubah isi di halaman Bundle')
            ->assertSeeHtml('href="'.e(route('shopper.products.bundles', ['cari' => 'SET-10'])).'"');

        Livewire::actingAs($this->admin)
            ->test('shopper-products.variant-stock', ['variant' => $case])
            ->assertActionVisible('stock')
            ->assertSeeHtml("mountAction('stock')")
            ->assertDontSee('Ubah isi di halaman Bundle');
    }

    public function test_a_bundle_product_names_its_contents_instead_of_offering_a_stock_change(): void
    {
        $charger = Product::factory()->create(['name' => 'Charger 20W', 'sku' => 'CHG-20', 'type' => ProductType::Standard]);
        $kit = Product::factory()->create(['name' => 'Paket Charger', 'sku' => 'KIT-1', 'type' => ProductType::Standard]);
        resolve(SaveBundle::class)->handle($kit, [['type' => 'product', 'id' => $charger->id, 'quantity' => 2]]);

        Livewire::actingAs($this->admin)
            ->test('shopper-products.form.inventory', ['product' => $kit])
            ->assertTableActionHidden('stock')
            ->assertDontSeeHtml("mountAction('stock'")
            ->assertSee('Stok mengikuti isi bundle')
            ->assertSee('Stok SKU ini mengikuti isinya: 2 × Charger 20W.')
            ->assertSeeHtml('href="'.e(route('shopper.products.bundles', ['cari' => 'KIT-1'])).'"');

        Livewire::actingAs($this->admin)
            ->test('shopper-products.form.inventory', ['product' => $charger])
            ->assertTableActionVisible('stock')
            ->assertSeeHtml("mountAction('stock'")
            ->assertDontSee('Stok mengikuti isi bundle');
    }

    public function test_a_stock_change_sent_for_a_bundle_writes_nothing(): void
    {
        [$bundle, $case] = $this->iphoneSet();
        $charger = Product::factory()->create(['name' => 'Charger 20W', 'sku' => 'CHG-20', 'type' => ProductType::Standard]);
        $kit = Product::factory()->create(['name' => 'Paket Charger', 'sku' => 'KIT-1', 'type' => ProductType::Standard]);
        $data = ['inventory' => $this->inventory->id, 'quantity' => 5, 'reason' => 'Stock opname'];

        // Both forms opened while the SKUs were plain, linked before staff submit:
        // the action is hidden by then, and a hidden action does not run.
        $variantForm = Livewire::actingAs($this->admin)
            ->test('shopper-products.variant-stock', ['variant' => $bundle])
            ->mountAction('stock')
            ->fillForm($data);
        $productForm = Livewire::actingAs($this->admin)
            ->test('shopper-products.form.inventory', ['product' => $kit])
            ->mountTableAction('stock')
            ->fillForm($data);

        resolve(SaveBundle::class)->handle($bundle, [['type' => 'variant', 'id' => $case->id, 'quantity' => 1]]);
        resolve(SaveBundle::class)->handle($kit, [['type' => 'product', 'id' => $charger->id, 'quantity' => 1]]);

        $variantForm->callMountedAction();
        $productForm->callMountedTableAction();

        $this->assertSame(0, InventoryHistory::query()->count());
    }

    public function test_a_plain_sku_still_takes_a_stock_change(): void
    {
        [, $case] = $this->iphoneSet();

        Livewire::actingAs($this->admin)
            ->test('shopper-products.variant-stock', ['variant' => $case])
            ->callAction('stock', data: ['inventory' => $this->inventory->id, 'quantity' => 5, 'reason' => 'Stock opname']);

        $this->assertSame(5, $case->stockInventory($this->inventory->id));
    }

    /** @return array{0: ProductVariant, 1: ProductVariant, 2: ProductVariant} */
    private function iphoneSet(): array
    {
        $listing = Product::factory()->create(['name' => 'Set iPhone 17', 'type' => ProductType::Variant]);

        return [
            ProductVariant::query()->create(['product_id' => $listing->id, 'name' => 'Bundle Case + TG', 'sku' => 'SET-10']),
            ProductVariant::query()->create(['product_id' => $listing->id, 'name' => 'Case Clear', 'sku' => 'SET-19']),
            ProductVariant::query()->create(['product_id' => $listing->id, 'name' => 'TG Clear', 'sku' => 'SET-20']),
        ];
    }
}
