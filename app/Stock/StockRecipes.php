<?php

declare(strict_types=1);

namespace App\Stock;

use App\Models\BundleComponent;
use Illuminate\Database\Eloquent\Model;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;

/**
 * Reads recipes: the one place that knows which stock a SKU's sale takes.
 * Now: the components staff linked (bundle_components). For an order: what
 * its items say they were made of (BundleContents::COLUMN), whatever staff
 * linked or deleted since, so a cancel, return or staff move of an older
 * order moves what that order took.
 */
final class StockRecipes
{
    /** The SKU's recipe as staff linked it now. */
    public static function of(Model $sku): StockRecipe
    {
        $key = StockRecipe::key($sku->getMorphClass(), (int) $sku->getKey());

        return self::forKeys([$key])[$key];
    }

    /**
     * @param  iterable<Model>  $skus
     * @return array<string, StockRecipe> "type:id" => recipe now
     */
    public static function forModels(iterable $skus): array
    {
        $keys = [];

        foreach ($skus as $sku) {
            $keys[] = StockRecipe::key($sku->getMorphClass(), (int) $sku->getKey());
        }

        return self::forKeys($keys);
    }

    /**
     * One query for any number of SKUs.
     *
     * @param  iterable<string>  $keys  "type:id"
     * @return array<string, StockRecipe> "type:id" => recipe now
     */
    public static function forKeys(iterable $keys): array
    {
        $byType = [];

        foreach ($keys as $key) {
            [$type, $id] = StockRecipe::split($key);
            $byType[$type][$id] = $id;
        }

        if ($byType === []) {
            return [];
        }

        $components = [];

        BundleComponent::query()
            ->toBase()
            ->where(static function ($query) use ($byType): void {
                foreach ($byType as $type => $ids) {
                    $query->orWhere(static fn ($sku) => $sku->where('bundle_type', $type)->whereIn('bundle_id', array_values($ids)));
                }
            })
            ->get(['bundle_type', 'bundle_id', 'component_type', 'component_id', 'quantity'])
            ->each(static function (object $row) use (&$components): void {
                $components[StockRecipe::key((string) $row->bundle_type, (int) $row->bundle_id)][StockRecipe::key((string) $row->component_type, (int) $row->component_id)] = (int) $row->quantity;
            });

        $recipes = [];

        foreach ($byType as $type => $ids) {
            foreach ($ids as $id) {
                $recipes[StockRecipe::key($type, $id)] = StockRecipe::of($type, $id, $components[StockRecipe::key($type, $id)] ?? []);
            }
        }

        return $recipes;
    }

    /**
     * What each bundle among the recipes holds, as one value; null when none
     * is a bundle. A plan keeps it (AllocationPlan::$bundles): an order sees
     * that a bundle was relinked after the buyer picked the courier.
     *
     * @param  array<string, StockRecipe>  $recipes
     */
    public static function fingerprint(array $recipes): ?string
    {
        $bundles = [];

        foreach ($recipes as $recipe) {
            if ($recipe->bundle) {
                $bundles[$recipe->sku] = $recipe->units;
            }
        }

        if ($bundles === []) {
            return null;
        }

        ksort($bundles, SORT_STRING);

        return hash('sha256', json_encode($bundles, JSON_THROW_ON_ERROR));
    }

    /** The recipe the order moves this SKU's stock with (forOrder()). */
    public static function ofOrder(Order $order, string $type, int $id): StockRecipe
    {
        $key = StockRecipe::key($type, $id);

        return self::forOrder($order, [$key])[$key];
    }

    /**
     * The recipe each SKU's stock moves with for this order: what the order's
     * item of the SKU says it was made of (BundleContents::COLUMN; none = the
     * SKU itself, also when it became a bundle after the sale). Only a SKU
     * the order has no item of moves with its recipe now.
     *
     * @param  iterable<string>  $keys  "type:id"
     * @return array<string, StockRecipe>
     */
    public static function forOrder(Order $order, iterable $keys): array
    {
        $keys = collect($keys)->unique()->values();

        if ($keys->isEmpty()) {
            return [];
        }

        $sold = [];

        OrderItem::query()
            ->toBase()
            ->where('order_id', $order->getKey())
            ->orderBy('id')
            ->get(['product_type', 'product_id', BundleContents::COLUMN])
            ->each(static function (object $item) use (&$sold): void {
                $components = [];

                foreach (BundleContents::stored($item->{BundleContents::COLUMN}) ?? [] as $component) {
                    $components[StockRecipe::key($component->type, $component->id)] = $component->quantity;
                }

                $sold[StockRecipe::key((string) $item->product_type, (int) $item->product_id)] ??= $components;
            });

        $recipes = [];
        $notSold = [];

        foreach ($keys as $key) {
            [$type, $id] = StockRecipe::split($key);

            if (array_key_exists($key, $sold)) {
                $recipes[$key] = StockRecipe::of($type, $id, $sold[$key]);
            } else {
                $notSold[] = $key;
            }
        }

        return $recipes + self::forKeys($notSold);
    }
}
