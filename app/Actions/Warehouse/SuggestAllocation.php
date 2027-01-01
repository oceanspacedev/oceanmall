<?php

declare(strict_types=1);

namespace App\Actions\Warehouse;

use App\DTO\AllocationPlan;
use App\DTO\ShipmentDraft;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Shipping\InventoryOrigins;
use App\Shipping\ShippingCapabilities;
use App\Stock\StockPool;
use App\Stock\StockRecipe;
use App\Stock\StockRecipes;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Shopper\Cart\Exceptions\InsufficientStockException;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\Contracts\Stockable;
use Shopper\Core\Models\Inventory;

final readonly class SuggestAllocation
{
    /**
     * The warehouses each line ships from. Lines take from the stock in turn
     * (StockPool::servingOrder()), each from one warehouse if one can give it
     * all, the default first (StockPool::draw()). A line sold without stock
     * comes last and puts what none can give on the default warehouse, below
     * zero when its order reserves it. A bundle that misses a component is
     * never sold without stock (StockPool::incomplete()). The plan lists its
     * lines in cart order.
     *
     * @param  array<string, mixed>  $destination
     */
    public function handle(Cart $cart, array $destination): AllocationPlan
    {
        $cart->loadMissing('lines.purchasable');

        foreach ($cart->lines as $line) {
            if (! $line->purchasable instanceof Model) {
                throw new RuntimeException(sprintf(
                    'Cart line [%s] is missing purchasable [%s:%s].',
                    (string) $line->getKey(),
                    (string) $line->purchasable_type,
                    (string) $line->purchasable_id,
                ));
            }
        }

        $inventories = $this->eligibleInventories();
        $recipes = StockRecipes::forModels($cart->lines->pluck('purchasable'));
        // Per stock unit: a bundle and its component sold on their own take
        // from the same units. Read without a row lock, also inside a
        // transaction: a plan only suggests. The order's reservation locks the
        // product rows and allocates only what each warehouse holds then
        // (AllocationPlanStockAllocator). History rows locked here first,
        // inside the web card return's transaction, made that return and
        // another order wait on each other (PostgreSQL 40P01).
        $stock = StockPool::load($recipes, $inventories->modelKeys());
        $default = $inventories->firstWhere('is_default', true)?->id;
        /** @var array<int, list<array{0: int, 1: int}>> $allocations line id => [inventory id, units] */
        $allocations = [];

        foreach (StockPool::servingOrder($cart->lines, $recipes) as $line) {
            $purchasable = $line->purchasable;
            $remaining = (int) $line->quantity;
            $recipe = $recipes[StockRecipe::key($purchasable->getMorphClass(), (int) $purchasable->getKey())];

            foreach ($stock->draw($recipe, $remaining, $default) as [$inventoryId, $quantity]) {
                $allocations[(int) $line->id][] = [$inventoryId, $quantity];
                $remaining -= $quantity;
            }

            if ($remaining > 0 && self::sellsWithoutStock($purchasable) && ! $stock->incomplete($recipe)) {
                $fallbackInventory = $inventories->sortByDesc('is_default')->first();

                if ($fallbackInventory instanceof Inventory) {
                    $allocations[(int) $line->id][] = [(int) $fallbackInventory->id, $remaining];

                    if ($purchasable instanceof Stockable && $purchasable->tracksInventory()) {
                        $stock->take($recipe, (int) $fallbackInventory->id, $remaining);
                    }

                    $remaining = 0;
                }
            }

            if ($remaining > 0) {
                throw new InsufficientStockException($purchasable, (int) $line->quantity - $remaining, (int) $line->quantity);
            }
        }

        $shipments = [];
        $shipmentOrder = [];

        foreach ($cart->lines->sortBy('id') as $line) {
            foreach ($allocations[(int) $line->id] ?? [] as [$inventoryId, $quantity]) {
                $this->addShipmentLine($shipments, $shipmentOrder, $inventoryId, $line->purchasable, $quantity);
            }
        }

        // What each bundle among the lines the order takes stock for holds
        // now: place order compares it with the recipes it holds (CreateOrder).
        $tracked = $cart->lines->pluck('purchasable')
            ->filter(static fn (Model $sku): bool => $sku instanceof Stockable && $sku->tracksInventory())
            ->mapWithKeys(static fn (Model $sku): array => [StockRecipe::key($sku->getMorphClass(), (int) $sku->getKey()) => true])
            ->all();

        return new AllocationPlan(
            array_map(
                static fn (int $inventoryId): ShipmentDraft => new ShipmentDraft($inventoryId, $shipments[$inventoryId]),
                $shipmentOrder,
            ),
            StockRecipes::fingerprint(array_intersect_key($recipes, $tracked)),
        );
    }

    /** Sold whatever the stock says: backorder, a virtual product, or stock not tracked. */
    public static function sellsWithoutStock(Model $purchasable): bool
    {
        if ((bool) $purchasable->getAttribute('allow_backorder')) {
            return true;
        }

        if ($purchasable instanceof ProductVariant) {
            $purchasable->loadMissing('product');
            $parent = $purchasable->product;

            if ($parent instanceof Product && ((bool) $parent->allow_backorder || $parent->type === ProductType::Virtual)) {
                return true;
            }
        }

        if ($purchasable instanceof Product && $purchasable->type === ProductType::Virtual) {
            return true;
        }

        return $purchasable instanceof Stockable && ! $purchasable->tracksInventory();
    }

    /**
     * Inventories that can fulfill storefront shipments.
     *
     * When a configured shipping driver needs a warehouse origin (e.g. a
     * provider area id), only warehouses with an origin for that driver are
     * used — otherwise rate quotes stay empty.
     *
     * @return Collection<int, Inventory>
     */
    private function eligibleInventories(): Collection
    {
        $query = Inventory::query();
        $originDrivers = resolve(ShippingCapabilities::class)->originDriverFamilyCodes();

        if ($originDrivers !== []) {
            $origins = resolve(InventoryOrigins::class);
            $ids = [];

            foreach ($originDrivers as $driver) {
                array_push($ids, ...$origins->inventoryIdsFor($driver));
            }

            $query->whereIn('id', array_values(array_unique($ids)));
        }

        return $query->orderBy('id')->get();
    }

    /**
     * @param  array<int, list<array{purchasable_type: string, purchasable_id: int, qty: int}>>  $shipments
     * @param  list<int>  $shipmentOrder
     */
    private function addShipmentLine(array &$shipments, array &$shipmentOrder, int $inventoryId, Model $purchasable, int $quantity): void
    {
        if (! array_key_exists($inventoryId, $shipments)) {
            $shipments[$inventoryId] = [];
            $shipmentOrder[] = $inventoryId;
        }

        $shipments[$inventoryId][] = [
            'purchasable_type' => $purchasable->getMorphClass(),
            'purchasable_id' => (int) $purchasable->getKey(),
            'qty' => $quantity,
        ];
    }
}
