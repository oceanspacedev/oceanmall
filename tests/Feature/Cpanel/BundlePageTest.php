<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Actions\Product\SaveBundle;
use App\Livewire\Shopper\Bundles\BundleList;
use App\Livewire\Shopper\Bundles\BundleSkus;
use App\Livewire\Shopper\Pages\BundleIndex;
use App\Models\BundleComponent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Stock\BundleRefused;
use DOMDocument;
use DOMXPath;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Price;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The Bundle page: staff who see products read every bundle SKU with its
 * contents, stock and prices; staff who edit products link, change and
 * unlink bundles through SaveBundle.
 */
final class BundlePageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $reader;

    private Currency $idr;

    private Inventory $inventory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        $this->idr = $this->sellInRupiah();
        $this->inventory = Inventory::factory()->create(['is_default' => true]);
        $this->admin = User::factory()->create()->assignRole(config('shopper.admin.roles.admin'));
        foreach (['access_dashboard', 'browse_products'] as $name) {
            Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $this->reader = User::factory()->create()->givePermissionTo(['access_dashboard', 'browse_products']);
    }

    public function test_staff_who_see_products_read_each_bundle_with_its_contents_stock_and_prices(): void
    {
        [$bundle, $case, $glass] = $this->iphoneSet();
        resolve(SaveBundle::class)->handle($bundle, [
            ['type' => 'variant', 'id' => $case->id, 'quantity' => 1],
            ['type' => 'variant', 'id' => $glass->id, 'quantity' => 1],
        ]);
        $key = 'variant:'.$bundle->id;

        $this->actingAs($this->reader)->get(route('shopper.products.bundles'))->assertOk()->assertSee('Bundle Case + TG');

        Livewire::actingAs($this->reader)
            ->test(BundleIndex::class)
            ->assertCanSeeTableRecords([$key])
            ->assertTableColumnStateSet('name', 'Set iPhone 17 / Bundle Case + TG', $key)
            ->assertTableColumnStateSet('sku', 'SET-10', $key)
            ->assertTableColumnStateSet('contents', '1 × Case Clear, 1 × TG Clear', $key)
            ->assertTableColumnStateSet('stock', $bundle->fresh()->stock, $key)
            ->assertTableColumnFormattedStateSet('price', shopper_money_format(150000, 'IDR'), $key)
            ->assertTableColumnFormattedStateSet('contents_price', shopper_money_format(120000, 'IDR'), $key)
            ->assertSee('Bundle lebih mahal')
            ->assertActionVisible('export')
            ->assertActionHidden('create')
            ->assertActionHidden('import')
            ->assertTableActionHidden('edit', $key)
            ->assertTableActionHidden('unlink', $key);
    }

    public function test_staff_without_the_product_list_cannot_open_the_page(): void
    {
        $clerk = User::factory()->create()->givePermissionTo(['access_dashboard']);

        $this->actingAs($clerk)->get(route('shopper.products.bundles'))->assertRedirect(route('shopper.forbidden'));
        Livewire::actingAs($clerk)->test(BundleIndex::class)->assertForbidden();
    }

    public function test_the_menu_lists_the_page_under_products_for_staff_who_see_products(): void
    {
        $this->assertGreaterThan(0, $this->menuLinks($this->reader));
        $this->assertSame(0, $this->menuLinks(User::factory()->create()->givePermissionTo(['access_dashboard'])));
    }

    public function test_a_bundle_is_found_by_its_own_or_a_components_name_or_sku(): void
    {
        [$bundle, $case, $glass] = $this->iphoneSet();
        $charger = $this->product('Charger 20W', 'CHG-20');
        $cable = $this->product('Kabel USB-C', 'CBL-1');
        $kit = $this->product('Paket Charger', 'KIT-1');
        resolve(SaveBundle::class)->handle($bundle, [['type' => 'variant', 'id' => $case->id, 'quantity' => 1], ['type' => 'variant', 'id' => $glass->id, 'quantity' => 1]]);
        resolve(SaveBundle::class)->handle($kit, [['type' => 'product', 'id' => $charger->id, 'quantity' => 1], ['type' => 'product', 'id' => $cable->id, 'quantity' => 2]]);
        $set = 'variant:'.$bundle->id;
        $pack = 'product:'.$kit->id;

        $page = Livewire::actingAs($this->reader)->test(BundleIndex::class)->assertCanSeeTableRecords([$set, $pack]);

        $page->searchTable('set-10')->assertCanSeeTableRecords([$set])->assertCanNotSeeTableRecords([$pack]);
        $page->searchTable('tg clear')->assertCanSeeTableRecords([$set])->assertCanNotSeeTableRecords([$pack]);
        $page->searchTable('CBL-1')->assertCanSeeTableRecords([$pack])->assertCanNotSeeTableRecords([$set]);
        $page->searchTable('paket')->assertCanSeeTableRecords([$pack])->assertCanNotSeeTableRecords([$set]);
        $page->searchTable('tidak ada')->assertCountTableRecords(0)->assertSee('Ubah kata pencarian atau filternya.');
    }

    public function test_stock_and_prices_of_a_page_take_the_same_queries_for_one_bundle_or_many(): void
    {
        $count = function (int $bundles): int {
            BundleComponent::query()->delete();
            $component = $this->product('Isi '.$bundles, 'ISI-'.$bundles);

            foreach (range(1, $bundles) as $n) {
                resolve(SaveBundle::class)->handle($this->product("Bundle {$bundles}-{$n}", "B-{$bundles}-{$n}"), [['type' => 'product', 'id' => $component->id, 'quantity' => 2]]);
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            BundleList::figures(BundleList::all());
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $count(1);

        $this->assertSame($count(2), $count(6));
    }

    public function test_staff_who_edit_products_add_a_bundle(): void
    {
        [$bundle, $case, $glass] = $this->iphoneSet();

        Livewire::actingAs($this->admin)
            ->test(BundleIndex::class)
            ->callAction('create', data: [
                'sku' => 'variant:'.$bundle->id,
                'components' => [
                    ['sku' => 'variant:'.$case->id, 'quantity' => 1],
                    ['sku' => 'variant:'.$glass->id, 'quantity' => 2],
                ],
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Isi bundle Set iPhone 17 / Bundle Case + TG disimpan.')
            ->assertCanSeeTableRecords(['variant:'.$bundle->id]);

        $this->assertSame(
            [['variant', $case->id, 1], ['variant', $glass->id, 2]],
            $this->contentsOf($bundle),
        );
    }

    public function test_the_form_says_what_becomes_of_the_skus_own_stock(): void
    {
        [$bundle, $case] = $this->iphoneSet();
        $bundle->mutateStock($this->inventory->id, 20);

        Livewire::actingAs($this->admin)
            ->test(BundleIndex::class)
            ->mountAction('create')
            ->fillForm(['sku' => 'variant:'.$bundle->id])
            ->assertMountedActionModalSee('Stok sendiri 20 unit akan dikosongkan. Stok bundle lalu mengikuti isinya.')
            ->fillForm(['sku' => 'variant:'.$case->id])
            ->assertMountedActionModalSee('Stok bundle mengikuti isinya.')
            ->assertMountedActionModalDontSee('Stok sendiri 20 unit');
    }

    public function test_the_form_warns_but_saves_a_bundle_that_costs_more_than_its_contents(): void
    {
        [$bundle, $case, $glass] = $this->iphoneSet();

        Livewire::actingAs($this->admin)
            ->test(BundleIndex::class)
            ->mountAction('create')
            ->fillForm([
                'sku' => 'variant:'.$bundle->id,
                'components' => [['sku' => 'variant:'.$case->id, 'quantity' => 1], ['sku' => 'variant:'.$glass->id, 'quantity' => 1]],
            ])
            ->assertMountedActionModalSee('Bundle lebih mahal dari isinya')
            ->assertMountedActionModalSee('Harga jual '.shopper_money_format(150000, 'IDR').', isinya dibeli satu per satu '.shopper_money_format(120000, 'IDR').'.')
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertCount(2, $this->contentsOf($bundle));
    }

    public function test_a_bundle_save_bundle_refuses_is_said_on_the_form_and_nothing_is_stored(): void
    {
        [$bundle, $case] = $this->iphoneSet();
        $this->app->instance(SaveBundle::class, new class
        {
            public function handle(Model $sku, array $components, ?int $userId = null): void
            {
                throw new BundleRefused('SKU SET-19 sudah menjadi isi bundle SET-10. Pilih SKU itu.');
            }
        });

        Livewire::actingAs($this->admin)
            ->test(BundleIndex::class)
            ->callAction('create', data: [
                'sku' => 'variant:'.$bundle->id,
                'components' => [['sku' => 'variant:'.$case->id, 'quantity' => 1]],
            ])
            ->assertHasActionErrors(['components'])
            ->assertActionMounted('create')
            ->assertMountedActionModalSee('SKU SET-19 sudah menjadi isi bundle SET-10. Pilih SKU itu.');

        $this->assertSame(0, BundleComponent::query()->count());
    }

    public function test_changing_the_contents_replaces_them(): void
    {
        [$bundle, $case, $glass] = $this->iphoneSet();
        resolve(SaveBundle::class)->handle($bundle, [['type' => 'variant', 'id' => $case->id, 'quantity' => 1]]);

        Livewire::actingAs($this->admin)
            ->test(BundleIndex::class)
            ->mountTableAction('edit', 'variant:'.$bundle->id)
            ->assertSchemaStateSet(static fn (array $state): bool => $state['sku'] === 'variant:'.$bundle->id
                && array_values($state['components']) === [['sku' => 'variant:'.$case->id, 'quantity' => 1]])
            ->fillForm(['components' => [['sku' => 'variant:'.$glass->id, 'quantity' => 3]]])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertTableColumnStateSet('contents', '3 × TG Clear', 'variant:'.$bundle->id);

        $this->assertSame([['variant', $glass->id, 3]], $this->contentsOf($bundle));
    }

    public function test_unlinking_makes_the_sku_plain_again_after_a_confirmation(): void
    {
        [$bundle, $case] = $this->iphoneSet();
        resolve(SaveBundle::class)->handle($bundle, [['type' => 'variant', 'id' => $case->id, 'quantity' => 1]]);

        Livewire::actingAs($this->admin)
            ->test(BundleIndex::class)
            ->mountTableAction('unlink', 'variant:'.$bundle->id)
            ->assertMountedActionModalSee('Stoknya 0 sampai stoknya diisi di halaman produk.')
            ->callMountedTableAction()
            ->assertNotified('Set iPhone 17 / Bundle Case + TG sekarang SKU biasa.')
            ->assertCanNotSeeTableRecords(['variant:'.$bundle->id]);

        $this->assertSame([], $this->contentsOf($bundle));
    }

    public function test_a_form_opened_before_another_save_stores_nothing(): void
    {
        [$bundle, $case, $glass] = $this->iphoneSet();
        resolve(SaveBundle::class)->handle($bundle, [['type' => 'variant', 'id' => $case->id, 'quantity' => 1]]);
        $form = Livewire::actingAs($this->admin)
            ->test(BundleIndex::class)
            ->mountTableAction('edit', 'variant:'.$bundle->id)
            ->fillForm(['components' => [['sku' => 'variant:'.$case->id, 'quantity' => 3]]]);

        // Another staff member saves first.
        resolve(SaveBundle::class)->handle($bundle, [['type' => 'variant', 'id' => $glass->id, 'quantity' => 1]]);

        $form->callMountedTableAction()
            ->assertHasTableActionErrors(['components'])
            ->assertMountedActionModalSee('Isi paket SET-10 baru saja diubah orang lain. Muat ulang halaman.');

        $this->assertSame([['variant', $glass->id, 1]], $this->contentsOf($bundle));
    }

    public function test_unlinking_a_bundle_changed_since_the_confirmation_opened_stores_nothing(): void
    {
        [$bundle, $case, $glass] = $this->iphoneSet();
        resolve(SaveBundle::class)->handle($bundle, [['type' => 'variant', 'id' => $case->id, 'quantity' => 1]]);
        $confirmation = Livewire::actingAs($this->admin)
            ->test(BundleIndex::class)
            ->mountTableAction('unlink', 'variant:'.$bundle->id)
            ->assertMountedActionModalSee('1 × Case Clear');

        resolve(SaveBundle::class)->handle($bundle, [['type' => 'variant', 'id' => $glass->id, 'quantity' => 2]]);

        $confirmation->callMountedTableAction()
            ->assertNotified('Bundle tidak dilepas.');

        $this->assertSame([['variant', $glass->id, 2]], $this->contentsOf($bundle));
    }

    public function test_adding_a_bundle_for_a_sku_that_became_one_meanwhile_stores_nothing(): void
    {
        [$bundle, $case, $glass] = $this->iphoneSet();
        $form = Livewire::actingAs($this->admin)
            ->test(BundleIndex::class)
            ->mountAction('create')
            ->fillForm([
                'sku' => 'variant:'.$bundle->id,
                'components' => [['sku' => 'variant:'.$case->id, 'quantity' => 1]],
            ]);

        resolve(SaveBundle::class)->handle($bundle, [['type' => 'variant', 'id' => $glass->id, 'quantity' => 1]]);

        $form->callMountedAction()
            ->assertHasActionErrors(['components'])
            ->assertMountedActionModalSee('Isi paket SET-10 baru saja diubah orang lain. Muat ulang halaman.');

        $this->assertSame([['variant', $glass->id, 1]], $this->contentsOf($bundle));
    }

    /**
     * The listing of a bundle variant goes to the trash: the bundle stays on
     * the page and can be unlinked, which frees its component; its contents
     * change only once the product is restored, and the export leaves it
     * out, as an import could not read it back.
     */
    public function test_a_bundle_whose_listing_is_trashed_stays_listed_and_can_be_unlinked(): void
    {
        [$bundle] = $this->iphoneSet();
        $charger = $this->product('Charger 20W', 'CHG-20');
        $cable = $this->product('Kabel', 'KBL-1');
        resolve(SaveBundle::class)->handle($bundle, [['type' => 'product', 'id' => $charger->id, 'quantity' => 1]]);
        $bundle->product->delete();
        $key = 'variant:'.$bundle->id;

        $page = Livewire::actingAs($this->admin)
            ->test(BundleIndex::class)
            ->assertCanSeeTableRecords([$key])
            ->assertTableColumnStateSet('contents', '1 × Charger 20W', $key)
            ->mountTableAction('edit', $key)
            ->assertMountedActionModalSee('Produk Set iPhone 17 ada di sampah. Pulihkan produknya dulu, lalu ubah isi paketnya.');

        try {
            resolve(SaveBundle::class)->handle($bundle, [['type' => 'product', 'id' => $cable->id, 'quantity' => 1]]);
            $this->fail('A bundle whose listing is trashed is not changed.');
        } catch (BundleRefused $refused) {
            $this->assertSame('Produk Set iPhone 17 ada di sampah. Pulihkan produknya dulu, lalu ubah isi paketnya.', $refused->getMessage());
        }

        $download = Livewire::actingAs($this->admin)->test(BundleIndex::class)->callAction('export');
        $this->assertStringNotContainsString('SET-10', base64_decode((string) data_get($download->effects, 'download.content')));

        Livewire::actingAs($this->admin)
            ->test(BundleIndex::class)
            ->mountTableAction('unlink', $key)
            ->callMountedTableAction()
            ->assertNotified('Set iPhone 17 / Bundle Case + TG sekarang SKU biasa.');

        $this->assertSame([], $this->contentsOf($bundle));
        resolve(SaveBundle::class)->handle($charger, [['type' => 'product', 'id' => $cable->id, 'quantity' => 1]]);
        $this->assertSame([['product', $cable->id, 1]], $this->contentsOf($charger));
    }

    public function test_staff_who_only_see_products_change_nothing(): void
    {
        [$bundle, $case] = $this->iphoneSet();
        resolve(SaveBundle::class)->handle($bundle, [['type' => 'variant', 'id' => $case->id, 'quantity' => 1]]);

        // The buttons are not on the page, so as a forged request would.
        Livewire::actingAs($this->reader)
            ->test(BundleIndex::class)
            ->assertSee('Ekspor CSV')
            ->assertDontSeeHtml("mountAction('create')")
            ->assertDontSeeHtml("mountAction('import')")
            ->assertDontSee('Ubah isi')
            ->assertDontSee('Lepas bundle')
            ->call('mountAction', 'create')
            ->set('mountedActions.0.data', ['sku' => 'variant:'.$case->id, 'components' => ['a' => ['sku' => 'variant:'.$bundle->id, 'quantity' => 1]]])
            ->call('callMountedAction')
            ->call('mountAction', 'unlink', [], ['table' => true, 'recordKey' => 'variant:'.$bundle->id])
            ->call('callMountedAction')
            ->assertActionNotMounted();

        $this->assertSame([['variant', $case->id, 1]], $this->contentsOf($bundle));
        $this->assertSame([], $this->contentsOf($case));
    }

    public function test_the_sku_picker_finds_variants_and_products_without_variants_by_name_or_sku(): void
    {
        [$bundle, $case] = $this->iphoneSet();
        $charger = $this->product('Charger 20W', 'CHG-20');
        resolve(SaveBundle::class)->handle($bundle, [['type' => 'variant', 'id' => $case->id, 'quantity' => 1]]);

        $this->assertSame(['variant:'.$case->id => 'Set iPhone 17 / Case Clear · SET-19'], BundleSkus::search('case set-19'));
        $this->assertSame(['product:'.$charger->id => 'Charger 20W · CHG-20'], BundleSkus::search('chg'));
        $this->assertSame('Set iPhone 17 / Bundle Case + TG · SET-10 · bundle', BundleSkus::search('SET-10')['variant:'.$bundle->id]);
        $this->assertArrayNotHasKey('variant:'.$bundle->id, BundleSkus::search('SET-10', exceptBundles: true));
        $this->assertArrayNotHasKey('product:'.$bundle->product_id, BundleSkus::search('Set iPhone'));
    }

    /** @return array{0: ProductVariant, 1: ProductVariant, 2: ProductVariant} */
    private function iphoneSet(): array
    {
        $listing = Product::factory()->create(['name' => 'Set iPhone 17', 'type' => ProductType::Variant]);
        $bundle = ProductVariant::query()->create(['product_id' => $listing->id, 'name' => 'Bundle Case + TG', 'sku' => 'SET-10']);
        $case = ProductVariant::query()->create(['product_id' => $listing->id, 'name' => 'Case Clear', 'sku' => 'SET-19']);
        $glass = ProductVariant::query()->create(['product_id' => $listing->id, 'name' => 'TG Clear', 'sku' => 'SET-20']);

        foreach ([[$bundle, 150000], [$case, 70000], [$glass, 50000]] as [$sku, $amount]) {
            $this->price($sku, $amount);
        }

        return [$bundle, $case, $glass];
    }

    private function product(string $name, string $sku): Product
    {
        return Product::factory()->create(['name' => $name, 'sku' => $sku, 'type' => ProductType::Standard]);
    }

    private function price(Model $sku, int $amount): void
    {
        Price::query()->create([
            'priceable_type' => $sku->getMorphClass(),
            'priceable_id' => $sku->getKey(),
            'amount' => $amount,
            'currency_id' => $this->idr->id,
        ]);
    }

    /** @return list<array{0: string, 1: int, 2: int}> */
    private function contentsOf(Model $sku): array
    {
        return BundleComponent::query()
            ->where('bundle_type', $sku->getMorphClass())
            ->where('bundle_id', $sku->getKey())
            ->orderBy('component_type')
            ->orderBy('component_id')
            ->get()
            ->map(static fn (BundleComponent $row): array => [$row->component_type, $row->component_id, $row->quantity])
            ->all();
    }

    private function menuLinks(User $user): int
    {
        $response = $this->actingAs($user)->get(route('shopper.dashboard'))->assertOk();
        $document = new DOMDocument;
        $document->loadHTML((string) $response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $bundles = route('shopper.products.bundles');

        return (int) (new DOMXPath($document))->evaluate("count(//a[@href='{$bundles}'])");
    }
}
