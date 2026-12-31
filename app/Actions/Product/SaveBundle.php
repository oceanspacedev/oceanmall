<?php

declare(strict_types=1);

namespace App\Actions\Product;

use App\Models\BundleComponent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Stock\BundleChanged;
use App\Stock\BundleRefused;
use App\Stock\StockLevels;
use App\Stock\StockRecipe;
use App\Support\CatalogCache;
use App\Support\StockLock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Shopper\Core\Enum\ProductType;

/**
 * Links a SKU to the SKUs it consists of, replacing what it was linked to.
 * The bundle's stock is then what its components make up, and an order of it
 * takes theirs (App\Stock). One transaction: the bundle, its old and its new
 * components are held first (StockLock), so an order of the bundle never
 * takes components it no longer has, and two saves cannot nest bundles.
 * The components are read once held, so one deleted while the save waited
 * is refused like one deleted before. A form passes what the bundle held
 * when staff opened it: when the bundle holds something else once held,
 * another save came first and nothing is stored.
 */
final class SaveBundle
{
    public const int MAX_COMPONENTS = 10;

    public const int MAX_QUANTITY = 99;

    /** Stock history event of the row that empties a SKU's own stock when it becomes a bundle. */
    public const string OWN_STOCK_CLEARED_EVENT = 'bundle_own_stock_cleared';

    /**
     * @param  list<array{type: string, id: int, quantity: int}>  $components  Morph alias ("product", "variant"), id and units in one bundle; empty = the SKU is no bundle any more
     * @param  int|null  $userId  The staff member, named in the stock history
     * @param  array<string, int>|null  $expected  What the SKU held when staff opened the form, as held() gave it ([] = it was no bundle); null = whatever it holds
     * @return int The SKU's own units that were booked out
     *
     * @throws BundleRefused Nothing was stored
     */
    public function handle(Product|ProductVariant $sku, array $components, ?int $userId = null, ?array $expected = null): int
    {
        $wanted = self::wanted($sku, $components);

        return DB::transaction(static function () use ($sku, $wanted, $userId, $expected): int {
            try {
                StockLock::hold([$sku, ...self::rows($wanted)]);
            } catch (BundleChanged) {
                throw new BundleRefused(sprintf('Isi paket %s baru saja diubah orang lain. Muat ulang halaman.', self::label($sku)));
            }

            // Read once held: a component deleted while the rows were waited for is gone now.
            $sku = self::reread($sku) ?? throw new BundleRefused(sprintf('SKU %s sudah dihapus. Muat ulang halaman.', self::label($sku)));

            if ($expected !== null && self::held($sku->getMorphClass(), (int) $sku->getKey()) !== self::sorted($expected)) {
                throw new BundleRefused(sprintf('Isi paket %s baru saja diubah orang lain. Muat ulang halaman.', self::label($sku)));
            }
            $parts = self::components($wanted);

            if ($wanted !== []) {
                self::refuseTrashed($sku);
                self::refuseUnsellable($sku, $parts);
                self::refuseNesting($sku, $parts);
            }

            BundleComponent::query()
                ->where('bundle_type', $sku->getMorphClass())
                ->where('bundle_id', $sku->getKey())
                ->delete();

            foreach ($wanted as $key => $quantity) {
                [$type, $id] = StockRecipe::split($key);

                BundleComponent::query()->create([
                    'bundle_type' => $sku->getMorphClass(),
                    'bundle_id' => $sku->getKey(),
                    'component_type' => $type,
                    'component_id' => $id,
                    'quantity' => $quantity,
                ]);
            }

            DB::afterCommit(static fn () => CatalogCache::bump(CatalogCache::CATALOG));

            return $wanted === [] ? 0 : self::clearOwnStock($sku, $userId);
        });
    }

    /**
     * The components as asked, before anything is read.
     *
     * @param  list<array{type: string, id: int, quantity: int}>  $components
     * @return array<string, int> "type:id" => units in one bundle
     *
     * @throws BundleRefused
     */
    private static function wanted(Product|ProductVariant $sku, array $components): array
    {
        if (count($components) > self::MAX_COMPONENTS) {
            throw new BundleRefused(sprintf('Paket %s berisi lebih dari %d barang. Paket paling banyak berisi %d barang.', self::label($sku), self::MAX_COMPONENTS, self::MAX_COMPONENTS));
        }

        $wanted = [];

        foreach ($components as $component) {
            $type = (string) ($component['type'] ?? '');
            $id = (int) ($component['id'] ?? 0);
            $quantity = (int) ($component['quantity'] ?? 0);

            if (! in_array($type, ['product', 'variant'], true) || $id <= 0) {
                throw new BundleRefused(sprintf('Ada isi paket %s yang tidak dikenal. Muat ulang halaman.', self::label($sku)));
            }

            $key = StockRecipe::key($type, $id);

            if ($key === StockRecipe::key($sku->getMorphClass(), (int) $sku->getKey())) {
                throw new BundleRefused(sprintf('SKU %s tidak bisa menjadi isi paketnya sendiri.', self::label($sku)));
            }

            if (isset($wanted[$key])) {
                throw new BundleRefused(sprintf('Ada isi paket %s yang dipilih dua kali. Satukan jumlahnya di satu baris.', self::label($sku)));
            }

            if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
                throw new BundleRefused(sprintf('Jumlah tiap isi paket %s harus 1 sampai %d.', self::label($sku), self::MAX_QUANTITY));
            }

            $wanted[$key] = $quantity;
        }

        return $wanted;
    }

    /**
     * What the SKU holds now: "type:id" => units in one bundle, empty for a
     * SKU that is no bundle. A form keeps it from when it opened (handle()).
     *
     * @return array<string, int>
     */
    public static function held(string $type, int $id): array
    {
        return self::sorted(BundleComponent::query()
            ->toBase()
            ->where('bundle_type', $type)
            ->where('bundle_id', $id)
            ->get(['component_type', 'component_id', 'quantity'])
            ->mapWithKeys(static fn (object $row): array => [StockRecipe::key((string) $row->component_type, (int) $row->component_id) => (int) $row->quantity])
            ->all());
    }

    /**
     * @param  array<array-key, mixed>  $contents
     * @return array<string, int>
     */
    private static function sorted(array $contents): array
    {
        $sorted = [];

        foreach ($contents as $key => $units) {
            [$type, $id] = StockRecipe::split((string) $key);
            $sorted[StockRecipe::key($type, $id)] = (int) $units;
        }

        ksort($sorted, SORT_STRING);

        return $sorted;
    }

    /**
     * The components' rows for StockLock, by key: they are read once held.
     *
     * @param  array<string, int>  $wanted
     * @return list<Product|ProductVariant>
     */
    private static function rows(array $wanted): array
    {
        return array_map(static function (string $key): Product|ProductVariant {
            [$type, $id] = StockRecipe::split($key);

            return ($type === 'product' ? new Product : new ProductVariant)->forceFill(['id' => $id]);
        }, array_keys($wanted));
    }

    /**
     * @param  array<string, int>  $wanted
     * @return array<string, Product|ProductVariant> "type:id" => the component
     *
     * @throws BundleRefused
     */
    private static function components(array $wanted): array
    {
        $ids = ['product' => [], 'variant' => []];

        foreach (array_keys($wanted) as $key) {
            [$type, $id] = StockRecipe::split($key);
            $ids[$type][] = $id;
        }

        $found = [];

        foreach (Product::query()->withoutEagerLoads()->withCount('variants')->whereKey($ids['product'])->get() as $product) {
            $found[StockRecipe::key('product', (int) $product->id)] = $product;
        }

        // A variant whose product is trashed counts as deleted, as in its stock (StockLevels::existing()).
        foreach (ProductVariant::query()->withoutEagerLoads()->whereHas('product')->whereKey($ids['variant'])->get() as $variant) {
            $found[StockRecipe::key('variant', (int) $variant->id)] = $variant;
        }

        if (count($found) !== count($wanted)) {
            throw new BundleRefused('Ada barang isi paket yang sudah dihapus. Muat ulang halaman.');
        }

        return $found;
    }

    /**
     * The SKU as stored once held; a variant whose product is in the trash
     * included, so such a bundle can still be unlinked.
     */
    private static function reread(Product|ProductVariant $sku): Product|ProductVariant|null
    {
        return $sku instanceof Product
            ? Product::query()->withoutEagerLoads()->find($sku->getKey())
            : ProductVariant::query()->withoutEagerLoads()->with(['product' => static fn ($product) => $product->withTrashed()])->find($sku->getKey());
    }

    /**
     * A variant whose product is in the trash takes no contents: staff
     * restore the product first.
     *
     * @throws BundleRefused
     */
    private static function refuseTrashed(Product|ProductVariant $sku): void
    {
        if ($sku instanceof Product || $sku->product?->trashed() === false) {
            return;
        }

        throw new BundleRefused(sprintf('Produk %s ada di sampah. Pulihkan produknya dulu, lalu ubah isi paketnya.', $sku->product === null ? self::label($sku) : (string) $sku->product->name));
    }

    /**
     * Both sides are SKUs whose stock is counted: not a product sold through
     * its variants (each variant is a SKU), not an external or virtual product.
     *
     * @param  array<string, Product|ProductVariant>  $parts
     *
     * @throws BundleRefused
     */
    private static function refuseUnsellable(Product|ProductVariant $sku, array $parts): void
    {
        if ($sku instanceof Product) {
            $sku->loadCount('variants');

            if (self::hasVariants($sku)) {
                throw new BundleRefused(sprintf('Produk %s punya varian. Jadikan salah satu variannya paket.', self::label($sku)));
            }

            if (self::withoutStock($sku)) {
                throw new BundleRefused(sprintf('Produk %s tidak punya stok (virtual atau eksternal), jadi tidak bisa menjadi paket.', self::label($sku)));
            }
        }

        foreach ($parts as $part) {
            if ($part instanceof Product && self::hasVariants($part)) {
                throw new BundleRefused(sprintf('Produk %s punya varian. Pilih salah satu variannya sebagai isi paket.', self::label($part)));
            }

            if ($part instanceof Product && self::withoutStock($part)) {
                throw new BundleRefused(sprintf('Produk %s tidak punya stok (virtual atau eksternal), jadi tidak bisa menjadi isi paket.', self::label($part)));
            }
        }
    }

    /**
     * No bundle inside a bundle, read once the rows are held: a save that
     * nests them waits for this one and is refused then.
     *
     * @param  array<string, Product|ProductVariant>  $parts
     *
     * @throws BundleRefused
     */
    private static function refuseNesting(Product|ProductVariant $sku, array $parts): void
    {
        foreach ($parts as $key => $part) {
            [$type, $id] = StockRecipe::split($key);
            $inside = BundleComponent::query()->where('bundle_type', $type)->where('bundle_id', $id)->orderBy('id')->get();

            if ($inside->isNotEmpty()) {
                throw new BundleRefused(sprintf(
                    'SKU %s sudah menjadi paket berisi %s. Pilih %s sebagai isi paket %s.',
                    self::label($part),
                    self::labels($inside->map(static fn (BundleComponent $row): ?Model => $row->component)->all()),
                    $inside->count() === 1 ? 'SKU itu' : 'SKU-SKU itu',
                    self::label($sku),
                ));
            }
        }

        $holders = BundleComponent::query()
            ->where('component_type', $sku->getMorphClass())
            ->where('component_id', $sku->getKey())
            ->orderBy('id')
            ->get();

        if ($holders->isNotEmpty()) {
            throw new BundleRefused(sprintf(
                'SKU %s sudah menjadi isi paket %s, jadi tidak bisa menjadi paket. Paket tidak bisa berisi paket lain.',
                self::label($sku),
                self::labels($holders->map(static fn (BundleComponent $row): ?Model => $row->bundle)->all()),
            ));
        }
    }

    /**
     * A bundle sells only its components' stock: what it held of its own
     * goes, one row per warehouse above zero that brings it to 0. Staff count
     * it again and enter it if the SKU becomes plain later. A warehouse below
     * zero (orders sold on backorder hold units it never had) keeps what it
     * owes, hidden while the SKU is a bundle: those orders' cancels bring it
     * back to 0, and no unit is made up that never existed.
     *
     * @return int The units that went
     */
    private static function clearOwnStock(Product|ProductVariant $sku, ?int $userId): int
    {
        $cleared = 0;
        $own = StockLevels::sums([StockRecipe::key($sku->getMorphClass(), (int) $sku->getKey())]);

        foreach (reset($own) ?: [] as $inventoryId => $units) {
            if ($units <= 0) {
                continue;
            }

            // Its own ledger, not createStockMutation(): a bundle's stock is never typed in.
            $sku->inventoryHistories()->create([
                'quantity' => -$units,
                'old_quantity' => $units,
                'event' => self::OWN_STOCK_CLEARED_EVENT,
                'description' => 'Stok sendiri dikosongkan: SKU ini sekarang paket',
                'inventory_id' => $inventoryId,
                'user_id' => $userId,
            ]);
            $cleared += $units;
        }

        return $cleared;
    }

    private static function hasVariants(Product $product): bool
    {
        return $product->type === ProductType::Variant || (int) $product->getAttribute('variants_count') > 0;
    }

    /** External, virtual or without a type: its stock is never counted. */
    private static function withoutStock(Product $product): bool
    {
        return ! $product->tracksInventory();
    }

    /** The SKU as staff know it: its code, else its name. */
    private static function label(Model $sku): string
    {
        $code = trim((string) $sku->getAttribute('sku'));

        return $code !== '' ? $code : (string) $sku->getAttribute('name');
    }

    /** @param  list<Model|null>  $skus */
    private static function labels(array $skus): string
    {
        return collect($skus)
            ->map(static fn (?Model $sku): string => $sku instanceof Model ? self::label($sku) : 'barang yang sudah dihapus')
            ->join(', ', ' dan ');
    }
}
