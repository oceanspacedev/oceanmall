<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Actions\Product\BundleCsv;
use App\Actions\Product\ImportBundles;
use App\Actions\Product\SaveBundle;
use App\Livewire\Shopper\Pages\BundleIndex;
use App\Models\BundleComponent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Stock\BundleRefused;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\InventoryHistory;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The bundle CSV on the Bundle page: read by header name, checked whole
 * before anything is stored, every error with its row, a summary staff
 * confirm, and an export that imports again unchanged.
 */
final class BundleImportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Inventory $inventory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        $this->sellInRupiah();
        $this->inventory = Inventory::factory()->create(['is_default' => true]);
        $this->admin = User::factory()->create()->assignRole(config('shopper.admin.roles.admin'));
    }

    public function test_bundles_are_stored_once_staff_confirm_the_summary(): void
    {
        [$set, $case, $glass] = $this->iphoneSet();
        $charger = $this->product('Charger 20W', 'CHG-20');
        $kit = $this->product('Paket Charger', 'KIT-1');
        $kit->mutateStock($this->inventory->id, 7);
        $set->mutateStock($this->inventory->id, 20);
        resolve(SaveBundle::class)->handle($kit, [['type' => 'product', 'id' => $charger->id, 'quantity' => 1]]);

        // Semicolons, a byte order mark, columns in another order and one more column.
        $page = $this->upload("\xEF\xBB\xBFjumlah;catatan;SKU_ISI;sku_bundle\n1;;SET-19;SET-10\n1;;SET-20;SET-10\n\n2;ganti;CHG-20;KIT-1\n")
            ->assertSee('Periksa sebelum mengimpor')
            ->assertSeeHtmlInOrder(['Bundle baru', '1', 'Isinya diubah', '1', 'Tidak berubah', '0', 'Stok sendiri dikosongkan', '20 unit'])
            ->assertSee('Set iPhone 17 / Bundle Case + TG')
            ->assertActionVisible('confirmImport');

        $this->assertSame([], $this->contentsOf($set));

        $page->callAction('confirmImport')
            ->assertNotified('Impor selesai.')
            ->assertDontSee('Periksa sebelum mengimpor')
            ->assertCanSeeTableRecords(['variant:'.$set->id, 'product:'.$kit->id]);

        $this->assertSame([['variant', $case->id, 1], ['variant', $glass->id, 1]], $this->contentsOf($set));
        $this->assertSame([['product', $charger->id, 2]], $this->contentsOf($kit));
    }

    public function test_every_error_is_listed_with_its_row_and_nothing_is_stored(): void
    {
        [$set, $case] = $this->iphoneSet();
        $this->product('Kabel Lama', 'DUP-1');
        ProductVariant::query()->create(['product_id' => $set->product_id, 'name' => 'Kabel Baru', 'sku' => 'DUP-1']);
        $listing = Product::factory()->create(['name' => 'Kaos', 'sku' => 'KAOS', 'type' => ProductType::Variant]);
        ProductVariant::query()->create(['product_id' => $listing->id, 'name' => 'Hitam', 'sku' => 'KAOS-H']);

        $this->upload(implode("\n", [
            'sku_bundle,sku_isi,jumlah',
            'SET-10,SET-19,1',
            'SET-10,TIDAK-ADA,1',
            'SET-10,SET-19,2',
            'SET-10,DUP-1,1',
            'SET-10,SET-20,0',
            'SET-10,SET-20,dua',
            'KAOS,SET-19,1',
            ',SET-19,1',
            'set-10,SET-19,1',
        ]))
            ->assertSee('Berkas belum bisa diimpor')
            ->assertSee('Tidak ada yang disimpan.')
            ->assertSeeHtmlInOrder([
                'Baris 3', 'SKU isi &quot;TIDAK-ADA&quot; tidak ditemukan.',
                'Baris 4', 'SKU isi &quot;SET-19&quot; sudah ada di baris 2 untuk bundle &quot;SET-10&quot;.',
                'Baris 5', 'SKU &quot;DUP-1&quot; dipakai oleh lebih dari satu barang: Set iPhone 17 / Kabel Baru, Kabel Lama.',
                'Baris 6', 'jumlah harus bilangan bulat 1 sampai 99, bukan &quot;0&quot;.',
                'Baris 7', 'jumlah harus bilangan bulat 1 sampai 99, bukan &quot;dua&quot;.',
                'Baris 8', 'SKU &quot;KAOS&quot; milik produk yang punya varian. Pakai SKU variannya.',
                'Baris 9', 'sku_bundle kosong.',
                'Baris 10', 'SKU bundle &quot;set-10&quot; tidak ditemukan.',
            ])
            ->assertActionHidden('confirmImport')
            ->assertDontSeeHtml("mountAction('confirmImport')")
            ->assertActionVisible('dropImport');

        $this->assertSame(0, BundleComponent::query()->count());
    }

    public function test_a_file_staff_cannot_import_says_why(): void
    {
        $this->upload("sku,isi,qty\nSET-10,SET-19,1\n")
            ->assertSee('Baris judul tidak punya kolom sku_bundle, sku_isi, jumlah.');

        $this->upload("sku_bundle,sku_isi,jumlah\n")
            ->assertSee('Berkasnya tidak berisi baris di bawah baris judul.');

        $this->upload("sku_bundle,sku_isi,jumlah\n".str_repeat("SET-10,SET-19,1\n", 5001))
            ->assertSee('Berkasnya lebih dari 5.000 baris. Bagi menjadi beberapa berkas.');

        $this->upload("sku_bundle,sku_isi,jumlah\n\xC0\xFF,SET-19,1\n")
            ->assertSee('Berkas bukan teks UTF-8.');
    }

    public function test_a_bundle_save_bundle_refuses_shows_with_its_rows_and_stores_none_of_the_file(): void
    {
        [$set, $case, $glass] = $this->iphoneSet();
        $charger = $this->product('Charger 20W', 'CHG-20');
        $kit = $this->product('Paket Charger', 'KIT-1');
        $refuse = new class
        {
            public bool $now = false;

            public function handle(Model $sku, array $components, ?int $userId = null): void
            {
                if ($this->now && $sku->sku === 'SET-10') {
                    throw new BundleRefused('SKU SET-10 sudah menjadi isi bundle KIT-1. Pilih SKU lain.');
                }

                (new SaveBundle)->handle($sku, $components, $userId);
            }
        };
        $this->app->instance(SaveBundle::class, $refuse);
        $csv = "sku_bundle,sku_isi,jumlah\nKIT-1,CHG-20,1\nSET-10,SET-19,1\nSET-10,SET-20,1\n";

        // Checked while SaveBundle accepts it; refused when staff confirm.
        $page = $this->upload($csv)->assertActionVisible('confirmImport');
        $refuse->now = true;

        $page->callAction('confirmImport')
            ->assertNotified('Tidak ada yang disimpan.')
            ->assertSee('Berkas belum bisa diimpor')
            ->assertSeeHtmlInOrder(['Baris 3–4', 'SKU SET-10 sudah menjadi isi bundle KIT-1. Pilih SKU lain.']);

        $this->assertSame(0, BundleComponent::query()->count(), 'KIT-1 was stored before SET-10 was refused.');

        // A check finds the refusal before staff confirm.
        $this->upload($csv)
            ->assertSee('Berkas belum bisa diimpor')
            ->assertSeeHtmlInOrder(['Baris 3–4', 'SKU SET-10 sudah menjadi isi bundle KIT-1. Pilih SKU lain.'])
            ->assertActionHidden('confirmImport');
        $this->assertSame(0, BundleComponent::query()->count());
    }

    public function test_a_bundle_changed_after_the_check_is_checked_again_before_anything_is_stored(): void
    {
        [$set, $case, $glass] = $this->iphoneSet();
        $page = $this->upload("sku_bundle,sku_isi,jumlah\nSET-10,SET-19,1\n")->assertSeeHtmlInOrder(['Bundle baru', '1']);

        resolve(SaveBundle::class)->handle($set, [['type' => 'variant', 'id' => $glass->id, 'quantity' => 1]]);

        $page->callAction('confirmImport')
            ->assertNotified('Data berubah sejak diperiksa.')
            ->assertSeeHtmlInOrder(['Bundle baru', '0', 'Isinya diubah', '1']);
        $this->assertSame([['variant', $glass->id, 1]], $this->contentsOf($set));

        $page->callAction('confirmImport')->assertNotified('Impor selesai.');
        $this->assertSame([['variant', $case->id, 1]], $this->contentsOf($set));
    }

    /**
     * A colleague relinked a bundle after the file was checked: the summary
     * shown again says what the file now replaces, so pressing Impor once
     * more cannot undo their change unseen.
     */
    public function test_the_summary_names_each_bundle_the_file_changes_with_what_it_holds_and_will_hold(): void
    {
        [$set, $case, $glass] = $this->iphoneSet();
        $charger = $this->product('Charger 20W', 'CHG-20');
        $kit = $this->product('Paket Charger', 'KIT-1');
        resolve(SaveBundle::class)->handle($set, [['type' => 'variant', 'id' => $case->id, 'quantity' => 1]]);
        resolve(SaveBundle::class)->handle($kit, [['type' => 'product', 'id' => $charger->id, 'quantity' => 1]]);
        $csv = "sku_bundle,sku_isi,jumlah\nSET-10,SET-19,1\nSET-10,SET-20,2\nKIT-1,CHG-20,1\n";

        $this->assertSame([[
            'sku' => 'SET-10',
            'name' => 'Set iPhone 17 / Bundle Case + TG',
            'before' => ['1 × Case Clear (SET-19)'],
            'after' => ['1 × Case Clear (SET-19)', '2 × TG Clear (SET-20)'],
        ]], resolve(ImportBundles::class)->check($csv)->changes, 'The unchanged kit is not listed.');

        $page = $this->upload($csv)->assertSeeHtmlInOrder([
            'Isinya diubah', '1', 'Tidak berubah', '1',
            'SET-10', 'Set iPhone 17 / Bundle Case + TG', '1 × Case Clear (SET-19)', '1 × Case Clear (SET-19)', '2 × TG Clear (SET-20)',
        ]);

        // A colleague puts three glasses in the set meanwhile.
        resolve(SaveBundle::class)->handle($set, [['type' => 'variant', 'id' => $glass->id, 'quantity' => 3]]);

        $page->callAction('confirmImport')
            ->assertNotified('Data berubah sejak diperiksa.')
            ->assertSeeHtmlInOrder(['SET-10', 'Set iPhone 17 / Bundle Case + TG', '3 × TG Clear (SET-20)', '1 × Case Clear (SET-19)', '2 × TG Clear (SET-20)']);
        $this->assertSame([['variant', $glass->id, 3]], $this->contentsOf($set), 'Nothing was stored.');
    }

    public function test_a_file_that_changes_nothing_offers_nothing_to_import(): void
    {
        [$set, $case] = $this->iphoneSet();
        resolve(SaveBundle::class)->handle($set, [['type' => 'variant', 'id' => $case->id, 'quantity' => 1]]);

        $this->upload("sku_bundle,sku_isi,jumlah\n SET-10 , SET-19 ,1\n")
            ->assertSee('Tidak ada yang berubah')
            ->assertSeeHtmlInOrder(['Tidak berubah', '1'])
            ->assertActionHidden('confirmImport')
            ->assertDontSeeHtml("mountAction('confirmImport')")
            ->assertSee('Tutup')
            ->callAction('dropImport')
            ->assertDontSee('Tidak ada yang berubah');
    }

    public function test_the_export_imports_again_unchanged_and_escapes_formulas(): void
    {
        [$set, $case, $glass] = $this->iphoneSet();
        $formula = $this->product('=HYPERLINK("http://x")', '+62-CASE');
        $kit = $this->product('Paket "Hemat", isi 2', '@KIT');
        resolve(SaveBundle::class)->handle($set, [['type' => 'variant', 'id' => $case->id, 'quantity' => 1], ['type' => 'variant', 'id' => $glass->id, 'quantity' => 2]]);
        resolve(SaveBundle::class)->handle($kit, [['type' => 'product', 'id' => $formula->id, 'quantity' => 3]]);

        $download = Livewire::actingAs($this->admin)
            ->test(BundleIndex::class)
            ->callAction('export')
            ->assertFileDownloaded('oceanmall-bundle-'.now()->format('Ymd').'.csv', contentType: 'text/csv; charset=UTF-8');
        $csv = base64_decode((string) data_get($download->effects, 'download.content'));

        $this->assertStringStartsWith("\xEF\xBB\xBFsku_bundle,nama_bundle,sku_isi,nama_isi,jumlah\n", $csv);
        $this->assertStringContainsString("'@KIT,\"Paket \"\"Hemat\"\", isi 2\",'+62-CASE,\"'=HYPERLINK(\"\"http://x\"\")\",3", $csv);
        $this->assertStringContainsString('SET-10,"Set iPhone 17 / Bundle Case + TG",SET-20,"TG Clear",2', $csv);

        $this->upload($csv)
            ->assertSee('Tidak ada yang berubah')
            ->assertSeeHtmlInOrder(['Bundle baru', '0', 'Isinya diubah', '0', 'Tidak berubah', '2']);
    }

    public function test_cells_are_read_back_as_written(): void
    {
        foreach (['=SUM(A1)', '+62', '-1', '@x', "'quoted", "'=x", 'SET-10', '', "\tTAB"] as $text) {
            $this->assertSame($text, BundleCsv::value(BundleCsv::cell($text)), $text);
        }

        $this->assertSame('SET-10', BundleCsv::value('  SET-10 '));

        $this->assertSame("'62", BundleCsv::value("'62"), 'An apostrophe staff typed before a digit stays.');
    }

    /**
     * Linking clears a SKU's own units only where a warehouse holds some: a
     * warehouse below zero keeps what orders owe it. The summary lists and
     * adds up exactly what the import clears.
     */
    public function test_the_summary_adds_up_only_the_own_units_the_import_clears(): void
    {
        $second = Inventory::factory()->create(['is_default' => false]);
        $counted = $this->product('Paket A', 'PKT-A');
        $owed = $this->product('Paket B', 'PKT-B');
        $part = $this->product('Charger 20W', 'CHG-20');
        $counted->mutateStock($this->inventory->id, 5);
        $counted->decreaseStock($second->id, 2);
        $owed->decreaseStock($this->inventory->id, 5);
        $csv = "sku_bundle,sku_isi,jumlah\nPKT-A,CHG-20,1\nPKT-B,CHG-20,1\n";

        $check = resolve(ImportBundles::class)->check($csv);

        $this->assertSame([['sku' => 'PKT-A', 'name' => 'Paket A', 'units' => 5]], $check->cleared);
        $this->assertSame(5, $check->clearedUnits());
        $this->assertTrue(resolve(ImportBundles::class)->apply($csv, $check->fingerprint, $this->admin->id)->applied);
        $this->assertSame([0, -2], [$this->ownIn($counted, $this->inventory), $this->ownIn($counted, $second)]);
        $this->assertSame(-5, $this->ownIn($owed, $this->inventory));
    }

    /** Barcodes are SKUs: "0", "001" and "1", or "1E3" and "1000", are different SKUs. */
    public function test_skus_that_look_like_numbers_are_matched_as_written(): void
    {
        $kit = $this->product('Paket Barcode', '8991');
        $parts = array_map(fn (string $sku): Product => $this->product("Barang {$sku}", $sku), ['0', '001', '1', '1E3', '1000']);
        $csv = "sku_bundle,sku_isi,jumlah\n".implode('', array_map(static fn (Product $part): string => "8991,{$part->sku},1\n", $parts));

        $check = resolve(ImportBundles::class)->check($csv);

        $this->assertSame([], $check->errors);
        $this->assertTrue(resolve(ImportBundles::class)->apply($csv, $check->fingerprint, $this->admin->id)->applied);
        $this->assertSame(
            array_map(static fn (Product $part): array => ['product', $part->id, 1], $parts),
            $this->contentsOf($kit),
        );

        $download = Livewire::actingAs($this->admin)->test(BundleIndex::class)->callAction('export');
        $this->upload(base64_decode((string) data_get($download->effects, 'download.content')))
            ->assertSee('Tidak ada yang berubah');
    }

    /**
     * The file is judged by the store it leaves: SET-19 comes out of SET-30
     * and becomes a bundle itself, which is valid once both are saved,
     * whichever of them is saved first.
     */
    public function test_a_file_that_takes_a_sku_out_of_a_bundle_and_makes_it_one_is_imported(): void
    {
        [, $case, $glass] = $this->iphoneSet();
        $set = ProductVariant::query()->create(['product_id' => $case->product_id, 'name' => 'Bundle Case', 'sku' => 'SET-30']);
        resolve(SaveBundle::class)->handle($set, [['type' => 'variant', 'id' => $case->id, 'quantity' => 1]]);
        $csv = "sku_bundle,sku_isi,jumlah\nSET-30,SET-20,1\nSET-19,SET-20,1\n";

        $check = resolve(ImportBundles::class)->check($csv);

        $this->assertSame([], $check->errors);
        $this->assertTrue(resolve(ImportBundles::class)->apply($csv, $check->fingerprint, $this->admin->id)->applied);
        $this->assertSame([['variant', $glass->id, 1]], $this->contentsOf($set));
        $this->assertSame([['variant', $glass->id, 1]], $this->contentsOf($case));
    }

    public function test_a_file_that_nests_bundles_is_refused_whatever_its_order(): void
    {
        [$set, $case, $glass] = $this->iphoneSet();

        foreach (["SET-10,SET-19,1\nSET-19,SET-20,1\n", "SET-19,SET-20,1\nSET-10,SET-19,1\n"] as $rows) {
            $check = resolve(ImportBundles::class)->check("sku_bundle,sku_isi,jumlah\n".$rows);

            $this->assertTrue($check->failed(), $rows);
            $this->assertStringContainsString('SKU SET-19 sudah menjadi', implode(' ', array_column($check->errors, 'message')), $rows);
        }

        $this->assertSame(0, BundleComponent::query()->count());
    }

    /** A product sold through its variants is no SKU of its own: the variant that carries the same SKU is meant. */
    public function test_a_listing_that_carries_its_variants_sku_is_no_second_holder(): void
    {
        $listing = Product::factory()->create(['name' => 'Kaos', 'sku' => 'KAOS-H', 'type' => ProductType::Variant]);
        $black = ProductVariant::query()->create(['product_id' => $listing->id, 'name' => 'Hitam', 'sku' => 'KAOS-H']);
        $charger = $this->product('Charger 20W', 'CHG-20');
        $shirt = Product::factory()->create(['name' => 'Kemeja', 'sku' => 'KMJ', 'type' => ProductType::Variant]);
        ProductVariant::query()->create(['product_id' => $shirt->id, 'name' => 'Putih', 'sku' => 'KMJ-P']);
        $csv = "sku_bundle,sku_isi,jumlah\nKAOS-H,CHG-20,1\n";

        $check = resolve(ImportBundles::class)->check($csv);

        $this->assertSame([], $check->errors);
        $this->assertTrue(resolve(ImportBundles::class)->apply($csv, $check->fingerprint, $this->admin->id)->applied);
        $this->assertSame([['product', $charger->id, 1]], $this->contentsOf($black));
        $this->assertSame(
            [['rows' => [2], 'message' => 'SKU "KMJ" milik produk yang punya varian. Pakai SKU variannya.']],
            resolve(ImportBundles::class)->check("sku_bundle,sku_isi,jumlah\nKMJ,CHG-20,1\n")->errors,
        );
    }

    public function test_staff_who_only_see_products_export_but_cannot_import(): void
    {
        Permission::query()->firstOrCreate(['name' => 'access_dashboard', 'guard_name' => 'web']);
        Permission::query()->firstOrCreate(['name' => 'browse_products', 'guard_name' => 'web']);
        $reader = User::factory()->create()->givePermissionTo(['access_dashboard', 'browse_products']);

        Livewire::actingAs($reader)
            ->test(BundleIndex::class)
            ->assertActionVisible('export')
            ->assertActionHidden('import')
            ->assertDontSeeHtml("mountAction('import')")
            ->assertActionHidden('confirmImport');
    }

    private function upload(string $csv): Testable
    {
        return Livewire::actingAs($this->admin)
            ->test(BundleIndex::class)
            ->callAction('import', data: ['file' => UploadedFile::fake()->createWithContent('bundle.csv', $csv)])
            ->assertHasNoActionErrors();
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

    private function product(string $name, string $sku): Product
    {
        return Product::factory()->create(['name' => $name, 'sku' => $sku, 'type' => ProductType::Standard]);
    }

    /** The SKU's own ledger in the warehouse, whatever it is linked to. */
    private function ownIn(Model $sku, Inventory $warehouse): int
    {
        return (int) InventoryHistory::query()
            ->where('stockable_type', $sku->getMorphClass())
            ->where('stockable_id', $sku->getKey())
            ->where('inventory_id', $warehouse->id)
            ->sum('quantity');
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
}
