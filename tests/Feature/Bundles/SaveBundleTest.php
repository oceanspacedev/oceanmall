<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Product\SaveBundle;
use App\Models\BundleComponent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Stock\BundleRefused;
use App\Support\CatalogCache;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\InventoryHistory;
use Tests\TestCase;

/**
 * Staff link a SKU to the SKUs it consists of. What cannot work as a bundle
 * is refused with a message that names the SKU, and nothing is stored.
 */
final class SaveBundleTest extends TestCase
{
    use BundleStore;
    use RefreshDatabase;

    public function test_a_sku_becoming_a_bundle_loses_its_own_stock_and_keeps_none_when_it_is_plain_again(): void
    {
        $this->stockIn($this->bundle, $this->cirebon, 5);
        $this->stockIn($this->bundle, $this->bandung, 2);
        $this->stockIn($this->case, $this->cirebon, 4);
        $this->stockIn($this->glass, $this->cirebon, 4);
        $staff = User::factory()->create();
        $version = CatalogCache::version(CatalogCache::CATALOG);

        resolve(SaveBundle::class)->handle($this->bundle, [
            ['type' => 'variant', 'id' => $this->case->id, 'quantity' => 1],
            ['type' => 'variant', 'id' => $this->glass->id, 'quantity' => 1],
        ], $staff->id);

        $this->assertSame([0, 0], $this->own($this->bundle));
        $this->assertSame(4, $this->bundle->fresh()->stock, 'What the components make up.');
        $cleared = InventoryHistory::query()->where('event', SaveBundle::OWN_STOCK_CLEARED_EVENT)->get();
        $this->assertEqualsCanonicalizing([[$this->cirebon->id, -5], [$this->bandung->id, -2]], $cleared->map(static fn (InventoryHistory $row): array => [(int) $row->inventory_id, (int) $row->quantity])->all());
        $this->assertSame([$staff->id], $cleared->pluck('user_id')->unique()->values()->all());
        $this->assertGreaterThan($version, CatalogCache::version(CatalogCache::CATALOG), 'Product pages read the new stock.');

        // Saved again: nothing more to clear.
        $this->linkBundle(glasses: 2);
        $this->assertSame(2, InventoryHistory::query()->where('event', SaveBundle::OWN_STOCK_CLEARED_EVENT)->count());

        resolve(SaveBundle::class)->handle($this->bundle, []);
        $this->assertSame(0, BundleComponent::query()->count());
        $this->assertSame(0, $this->bundle->fresh()->stock, 'Staff count it and enter it.');
        $this->assertSame([4, 0], $this->own($this->case));
    }

    /**
     * A SKU sold on backorder is linked while an order holds two units it
     * does not have (-2). Only stock above zero is cleared: the -2 stays,
     * hidden while the SKU is a bundle, and the order's cancel brings it
     * back to 0. Plain again, the SKU sells nothing that never existed.
     */
    public function test_a_sku_linked_below_zero_keeps_what_it_owes_until_the_order_gives_it_back(): void
    {
        ProductVariant::query()->whereKey($this->bundle->id)->update(['allow_backorder' => true]);
        $order = $this->ordered([[$this->bundle, 2]]);
        $this->stockIn($this->bundle, $this->bandung, 3);
        $this->assertSame([-2, 3], $this->own($this->bundle));

        $this->linkBundle();

        $this->assertSame([-2, 0], $this->own($this->bundle), 'Bandung is cleared, Cirebon still owes the order its units.');
        $this->assertEqualsCanonicalizing(
            [[$this->bandung->id, -3]],
            InventoryHistory::query()->where('event', SaveBundle::OWN_STOCK_CLEARED_EVENT)->get()->map(static fn (InventoryHistory $row): array => [(int) $row->inventory_id, (int) $row->quantity])->all(),
        );

        $this->postJson("/api/v1/orders/{$order->number}/cancel")->assertOk();
        resolve(SaveBundle::class)->handle($this->bundle, []);
        ProductVariant::query()->whereKey($this->bundle->id)->update(['allow_backorder' => false]);

        $this->assertSame([0, 0], $this->own($this->bundle));
        $this->assertSame(0, $this->bundle->fresh()->stock);
    }

    /**
     * @return array<string, array{0: Closure(self): array{0: Product|ProductVariant, 1: list<array{type: string, id: int, quantity: int}>}, 1: string}>
     */
    public static function refusals(): array
    {
        $component = static fn (Product|ProductVariant $sku, int $quantity = 1): array => ['type' => $sku->getMorphClass(), 'id' => (int) $sku->getKey(), 'quantity' => $quantity];

        return [
            'itself' => [static fn (self $test): array => [$test->bundle, [$component($test->case), $component($test->bundle)]], 'SKU SET-10 tidak bisa menjadi isi paketnya sendiri.'],
            'an external product' => [static fn (self $test): array => [$test->bundle, [$component(Product::factory()->external()->create(['sku' => 'EXT-1']))]], 'Produk EXT-1 tidak punya stok (virtual atau eksternal), jadi tidak bisa menjadi isi paket.'],
            'a virtual product' => [static fn (self $test): array => [$test->bundle, [$component(Product::factory()->virtual()->create(['sku' => 'VRT-1']))]], 'Produk VRT-1 tidak punya stok (virtual atau eksternal), jadi tidak bisa menjadi isi paket.'],
            'a product sold through its variants as a component' => [static fn (self $test): array => [$test->bundle, [$component($test->listing)]], 'Produk '.'%listing%'.' punya varian. Pilih salah satu variannya sebagai isi paket.'],
            'a product sold through its variants as the bundle' => [static fn (self $test): array => [$test->listing, [$component($test->case)]], 'Produk '.'%listing%'.' punya varian. Jadikan salah satu variannya paket.'],
            'a virtual product as the bundle' => [static fn (self $test): array => [Product::factory()->virtual()->create(['sku' => 'VRT-2']), [$component($test->case)]], 'Produk VRT-2 tidak punya stok (virtual atau eksternal), jadi tidak bisa menjadi paket.'],
            'a bundle as a component' => [static function (self $test) use ($component): array {
                $charger = Product::factory()->standard()->create(['sku' => 'CHG-20']);
                resolve(SaveBundle::class)->handle($charger, [$component($test->case), $component($test->glass, 2)]);

                return [$test->bundle, [$component($charger)]];
            }, 'SKU CHG-20 sudah menjadi paket berisi SET-19 dan SET-27. Pilih SKU-SKU itu sebagai isi paket SET-10.'],
            'a component as a bundle' => [static function (self $test) use ($component): array {
                $test->linkBundle();

                return [$test->glass, [$component($test->case)]];
            }, 'SKU SET-27 sudah menjadi isi paket SET-10, jadi tidak bisa menjadi paket. Paket tidak bisa berisi paket lain.'],
            'the same component twice' => [static fn (self $test): array => [$test->bundle, [$component($test->case), $component($test->case, 2)]], 'Ada isi paket SET-10 yang dipilih dua kali. Satukan jumlahnya di satu baris.'],
            'no unit' => [static fn (self $test): array => [$test->bundle, [$component($test->case, 0)]], 'Jumlah tiap isi paket SET-10 harus 1 sampai 99.'],
            'a hundred units' => [static fn (self $test): array => [$test->bundle, [$component($test->case, 100)]], 'Jumlah tiap isi paket SET-10 harus 1 sampai 99.'],
            'eleven components' => [static fn (self $test): array => [$test->bundle, array_map(
                static fn (int $n): array => $component(Product::factory()->standard()->create(['sku' => 'ISI-'.$n])),
                range(1, 11),
            )], 'Paket SET-10 berisi lebih dari 10 barang. Paket paling banyak berisi 10 barang.'],
            'a deleted component' => [static function (self $test) use ($component): array {
                $gone = $component($test->case);
                $test->case->delete();

                return [$test->bundle, [$gone]];
            }, 'Ada barang isi paket yang sudah dihapus. Muat ulang halaman.'],
        ];
    }

    /**
     * @param  Closure(self): array{0: Product|ProductVariant, 1: list<array{type: string, id: int, quantity: int}>}  $case
     */
    #[DataProvider('refusals')]
    public function test_what_cannot_be_a_bundle_is_refused_and_nothing_is_stored(Closure $case, string $message): void
    {
        $this->stockIn($this->glass, $this->cirebon, 3);
        [$sku, $components] = $case($this);
        $links = BundleComponent::query()->orderBy('id')->get(['bundle_id', 'component_id', 'quantity'])->toArray();
        $rows = InventoryHistory::query()->count();

        $refusal = null;

        try {
            resolve(SaveBundle::class)->handle($sku, $components);
        } catch (BundleRefused $e) {
            $refusal = $e->getMessage();
        }

        $this->assertSame(str_replace('%listing%', (string) $this->listing->sku, $message), $refusal);
        $this->assertSame($links, BundleComponent::query()->orderBy('id')->get(['bundle_id', 'component_id', 'quantity'])->toArray(), 'No link changed.');
        $this->assertSame($rows, InventoryHistory::query()->count(), 'No stock moved.');
    }

    /**
     * Two saves that would nest bundles (A takes B, B takes C) both hold B:
     * the second waits for the first and reads what it stored.
     */
    public function test_a_bundle_inside_a_bundle_is_looked_for_once_the_rows_are_held(): void
    {
        $statements = [];
        Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $this->linkBundle();

        $locked = collect($statements)->search(static fn (string $sql): bool => preg_match('/^select "id" from "'.preg_quote(shopper_table('product_variants'), '/').'" where "id" in \(.+\) order by "id" asc( for update)?$/', $sql) === 1);
        $holders = collect($statements)->search(static fn (string $sql): bool => str_starts_with($sql, 'select * from "bundle_components" where "component_type" = ?'));
        $this->assertIsInt($locked);
        $this->assertIsInt($holders);
        $this->assertLessThan($holders, $locked);
    }

    public function test_a_product_without_variants_can_bundle_a_product_and_a_variant(): void
    {
        $standard = Product::factory()->create(['type' => ProductType::Standard, 'sku' => 'PKT-1']);
        $charger = Product::factory()->standard()->create(['sku' => 'CHG-20']);

        resolve(SaveBundle::class)->handle($standard, [
            ['type' => 'product', 'id' => $charger->id, 'quantity' => 1],
            ['type' => 'variant', 'id' => $this->glass->id, 'quantity' => 3],
        ]);

        $this->assertEqualsCanonicalizing(
            [['product', $charger->id, 1], ['variant', $this->glass->id, 3]],
            BundleComponent::query()->get()->map(static fn (BundleComponent $row): array => [$row->component_type, $row->component_id, $row->quantity])->all(),
        );
    }
}
