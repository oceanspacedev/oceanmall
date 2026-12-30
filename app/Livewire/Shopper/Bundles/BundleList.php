<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Bundles;

use App\Models\BundleComponent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Stock\BundleContents;
use App\Stock\BundleItem;
use Illuminate\Database\Eloquent\Collection;

/**
 * Every bundle SKU as the Bundle page and its export list them: a fixed
 * number of queries for any number of bundles.
 */
final class BundleList
{
    /**
     * Bundles whose SKU still exists, by name; a variant whose product is in
     * the trash too (trashed), which staff can still unlink. A product put
     * in the trash is no bundle any more (HasBundleStock).
     *
     * @return array<string, array{type: string, id: int, name: string, sku: ?string, items: non-empty-list<BundleItem>, sku_model: Product|ProductVariant, trashed: bool}> "type:id" => bundle
     */
    public static function all(): array
    {
        $ids = BundleComponent::query()
            ->toBase()
            ->distinct()
            ->get(['bundle_type', 'bundle_id'])
            ->groupBy('bundle_type')
            ->map(static fn ($rows): array => $rows->pluck('bundle_id')->map(static fn (mixed $id): int => (int) $id)->all());

        $skus = collect()
            ->concat(ProductVariant::query()->withoutEagerLoads()->with(['product' => static fn ($product) => $product->withTrashed()->select(['id', 'name', 'deleted_at'])])->whereKey($ids->get('variant', []))->get())
            ->concat(Product::query()->withoutEagerLoads()->whereKey($ids->get('product', []))->get());

        $contents = [
            'variant' => BundleContents::now('variant', $ids->get('variant', [])),
            'product' => BundleContents::now('product', $ids->get('product', [])),
        ];

        return $skus
            ->filter(static fn (Product|ProductVariant $sku): bool => isset($contents[$sku->getMorphClass()][(int) $sku->getKey()]))
            ->map(static fn (Product|ProductVariant $sku): array => [
                'type' => $sku->getMorphClass(),
                'id' => (int) $sku->getKey(),
                'name' => BundleSkus::name($sku),
                'sku' => $sku->sku,
                'items' => $contents[$sku->getMorphClass()][(int) $sku->getKey()],
                'sku_model' => $sku,
                'trashed' => self::trashed($sku),
            ])
            ->sortBy(static fn (array $bundle): string => mb_strtolower($bundle['name'].' '.$bundle['sku']))
            ->keyBy(static fn (array $bundle): string => $bundle['type'].':'.$bundle['id'])
            ->all();
    }

    /** A variant whose product is in the trash: only unlinked until the product is restored. */
    public static function trashed(Product|ProductVariant $sku): bool
    {
        if ($sku instanceof Product) {
            return false;
        }

        // A product loaded without the trashed ones reads as null: gone or trashed alike.
        $product = $sku->relationLoaded('product') ? $sku->product : $sku->product()->withTrashed()->first();

        return $product === null || $product->trashed();
    }

    /**
     * Whether every typed word stands in the bundle's or a component's name
     * or SKU.
     *
     * @param  array{name: string, sku: ?string, items: list<BundleItem>}  $bundle
     */
    public static function matches(array $bundle, ?string $search): bool
    {
        $words = preg_split('/\s+/u', mb_strtolower(trim((string) $search)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $text = mb_strtolower(implode("\n", [
            $bundle['name'],
            (string) $bundle['sku'],
            ...array_map(static fn (BundleItem $item): string => $item->name."\n".$item->sku, $bundle['items']),
        ]));

        foreach ($words as $word) {
            if (! str_contains($text, $word)) {
                return false;
            }
        }

        return true;
    }

    /** "1 × Case Clear, 1 × TG Clear" */
    public static function contents(array $items): string
    {
        return implode(', ', array_map(static fn (BundleItem $item): string => $item->quantity.' × '.$item->name, $items));
    }

    /**
     * The figures of the bundles one page shows: stock, selling price and
     * what the contents cost one by one (null when a component has no price).
     *
     * @param  array<string, array{type: string, id: int, items: list<BundleItem>, sku_model: Product|ProductVariant}>  $bundles
     * @return array<string, array{stock: int, price: ?int, contents_price: ?int}>
     */
    public static function figures(array $bundles): array
    {
        foreach (['variant' => ProductVariant::class, 'product' => Product::class] as $type => $model) {
            $models = new Collection(array_values(array_map(
                static fn (array $bundle): Product|ProductVariant => $bundle['sku_model'],
                array_filter($bundles, static fn (array $bundle): bool => $bundle['type'] === $type),
            )));

            if ($models->isNotEmpty()) {
                $model::loadCurrentStock($models);
            }
        }

        $prices = BundleSkus::prices(collect($bundles)
            ->flatMap(static fn (array $bundle): array => [
                ['type' => $bundle['type'], 'id' => $bundle['id']],
                ...array_map(static fn (BundleItem $item): array => ['type' => $item->type, 'id' => $item->id], $bundle['items']),
            ])
            ->all());

        return array_map(static fn (array $bundle): array => [
            'stock' => (int) $bundle['sku_model']->stock,
            'price' => $prices[$bundle['type'].':'.$bundle['id']] ?? null,
            'contents_price' => self::contentsPrice($bundle['items'], $prices),
        ], $bundles);
    }

    /**
     * @param  list<BundleItem>|list<array{type: string, id: int, quantity: int}>  $items
     * @param  array<string, int>  $prices
     */
    public static function contentsPrice(array $items, array $prices): ?int
    {
        $sum = 0;

        foreach ($items as $item) {
            $item = $item instanceof BundleItem ? ['type' => $item->type, 'id' => $item->id, 'quantity' => $item->quantity] : $item;
            $price = $prices[$item['type'].':'.$item['id']] ?? null;

            if ($price === null) {
                return null;
            }

            $sum += $price * $item['quantity'];
        }

        return $sum;
    }
}
