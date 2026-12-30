<?php

declare(strict_types=1);

namespace App\Support;

use App\Stock\BundleChanged;
use App\Stock\StockRecipe;
use App\Stock\StockRecipes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use LogicException;
use Shopper\Core\Models\Order;

/**
 * The store's one order for locking stock rows (the product and variant
 * rows Shopper's LockingStockReserver locks before it reads or writes a
 * row's stock): products by id, then variants by id, then any other
 * stockable table by name and id. A product goes before a variant because
 * Shopper and staff save a product before its variants.
 *
 * Every transaction that locks more than one stock row takes them all here,
 * in one go, before it reads or writes any stock: place order (CreateOrder,
 * before Shopper reserves the lines in cart order) and the staff allocation
 * move (OverrideAllocation, before it moves the lines in the order staff
 * listed them). Two of them then wait at the first row they share holding
 * none of the others. Stock rows come after the cart's rows (CartLock) and,
 * in a staff transaction on an existing order, after the order row. Stock
 * release, restock and the staff stock forms lock no stock row: they only
 * insert stock history.
 *
 * A bundle's stock is its components' (App\Stock\StockRecipes): its rows
 * come with the bundle's, in the same one pass. The recipes are read again
 * once the rows are held, and a bundle whose components changed while the
 * lock was waited for is refused (BundleChanged): the rows held are not the
 * ones it takes now.
 */
final class StockLock
{
    /**
     * Holds these rows FOR UPDATE until the transaction ends, with the rows
     * of the components each bundle among them takes: as linked now, or as
     * the order took them ($order: a staff move of its lines).
     *
     * @param  iterable<Model>  $rows
     * @return array<string, StockRecipe> "type:id" of each product and variant among the rows => its recipe as
     *                                    read once held, which stays so until the transaction ends
     *
     * @throws BundleChanged A bundle's components changed while the rows were waited for
     */
    public static function hold(iterable $rows, ?Order $order = null): array
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('StockLock::hold() runs inside the transaction it serializes.');
        }

        $rows = collect($rows)->filter(static fn (mixed $row): bool => $row instanceof Model)->values();
        $skus = $rows->filter(self::isSku(...))->keyBy(static fn (Model $sku): string => StockRecipe::key($sku->getMorphClass(), (int) $sku->getKey()));
        $recipes = self::recipes($skus->keys()->all(), $order);
        $byTable = [];

        foreach ($rows as $row) {
            $byTable[$row->getTable()][(int) $row->getKey()] = $row;
        }

        foreach ($recipes as $recipe) {
            foreach (array_keys($recipe->units) as $unit) {
                [$type, $id] = StockRecipe::split($unit);
                $class = Relation::getMorphedModel($type) ?? $type;

                if (class_exists($class) && is_subclass_of($class, Model::class)) {
                    $component = (new $class)->forceFill([(new $class)->getKeyName() => $id]);
                    $byTable[$component->getTable()][$id] ??= $component;
                }
            }
        }

        collect($byTable)
            ->sortKeysUsing(static fn (string $a, string $b): int => strcmp(self::rank($a), self::rank($b)))
            ->each(static function (array $rows): void {
                $model = reset($rows);
                $ids = array_keys($rows);
                sort($ids);

                $model->newQueryWithoutScopes()
                    ->whereIn($model->getKeyName(), $ids)
                    ->orderBy($model->getKeyName())
                    ->lockForUpdate()
                    ->pluck($model->getKeyName());
            });

        $held = self::recipes($skus->keys()->all(), $order);

        foreach ($held as $key => $now) {
            if (! $now->equals($recipes[$key])) {
                throw new BundleChanged($skus[$key]);
            }
        }

        return $held;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, StockRecipe>
     */
    private static function recipes(array $keys, ?Order $order): array
    {
        if ($keys === []) {
            return [];
        }

        return $order instanceof Order ? StockRecipes::forOrder($order, $keys) : StockRecipes::forKeys($keys);
    }

    /** A product or variant row: a SKU whose stock may be a bundle's. */
    private static function isSku(Model $row): bool
    {
        return in_array($row->getTable(), [shopper_table('products'), shopper_table('product_variants')], true);
    }

    private static function rank(string $table): string
    {
        return match ($table) {
            shopper_table('products') => '0',
            shopper_table('product_variants') => '1',
            default => '2'.$table,
        };
    }
}
