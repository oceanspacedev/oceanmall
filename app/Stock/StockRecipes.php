<?php

declare(strict_types=1);

namespace App\Stock;

use App\Models\BundleComponent;
use Illuminate\Database\Eloquent\Model;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;

/**
 * Reads recipes: the one place that knows which stock a SKU's sale takes.
 * Now: the components staff linked (bundle_components). For an order: the
 * components its stock rows took (StockMovements), whatever staff linked
 * since, so a cancel, return or staff move of an older order moves what that
 * order took.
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

    /** The recipe the order moves this SKU's stock with (forOrder()). */
    public static function ofOrder(Order $order, string $type, int $id): StockRecipe
    {
        $key = StockRecipe::key($type, $id);

        return self::forOrder($order, [$key])[$key];
    }

    /**
     * The recipe each SKU's stock moves with for this order: the components
     * the order's rows took of it; the SKU itself when the order moved the
     * SKU's own stock (it was sold before the SKU became a bundle, so no
     * component was ever taken for it); else, for its first movement, the
     * recipe now.
     *
     * @param  iterable<string>  $keys  "type:id"
     * @return array<string, StockRecipe>
     */
    public static function forOrder(Order $order, iterable $keys): array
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
        $plain = [];

        InventoryHistory::query()
            ->toBase()
            ->where('reference_type', $order->getMorphClass())
            ->where('reference_id', $order->getKey())
            ->where(static function ($query) use ($byType): void {
                foreach ($byType as $type => $ids) {
                    $query->orWhere(static fn ($taken) => $taken->where('bundle_type', $type)->whereIn('bundle_id', array_values($ids)))
                        ->orWhere(static fn ($own) => $own->where('stockable_type', $type)->whereIn('stockable_id', array_values($ids))->whereNull('bundle_id')->whereNull('bundle_units'));
                }
            })
            ->orderBy('id')
            ->get(['stockable_type', 'stockable_id', 'quantity', 'bundle_type', 'bundle_id', 'bundle_units'])
            ->each(static function (object $row) use (&$components, &$plain): void {
                if ($row->bundle_id === null) {
                    $plain[StockRecipe::key((string) $row->stockable_type, (int) $row->stockable_id)] = true;

                    return;
                }

                $units = abs((int) $row->bundle_units);

                if ($units > 0) {
                    $components[StockRecipe::key((string) $row->bundle_type, (int) $row->bundle_id)][StockRecipe::key((string) $row->stockable_type, (int) $row->stockable_id)] ??= intdiv(abs((int) $row->quantity), $units);
                }
            });

        $recipes = [];
        $firstMovement = [];

        foreach ($byType as $type => $ids) {
            foreach ($ids as $id) {
                $key = StockRecipe::key($type, $id);

                match (true) {
                    isset($components[$key]) => $recipes[$key] = StockRecipe::of($type, $id, $components[$key]),
                    isset($plain[$key]) => $recipes[$key] = StockRecipe::plain($type, $id),
                    default => $firstMovement[] = $key,
                };
            }
        }

        return $recipes + self::forKeys($firstMovement);
    }
}
