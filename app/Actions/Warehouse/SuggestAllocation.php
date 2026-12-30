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
     * @param  array<string, mixed>  $destination
     */
    public function handle(Cart $cart, array $destination): AllocationPlan
    {
        $cart->loadMissing('lines.purchasable');

        $shipments = [];
        $shipmentOrder = [];
        $inventories = $this->eligibleInventories();
        $recipes = StockRecipes::forModels($cart->lines->pluck('purchasable')->filter(static fn (mixed $purchasable): bool => $purchasable instanceof Model));
        // Per stock unit: a bundle and its component sold on their own take
        // from the same units. Read without a row lock, also inside a
        // transaction: a plan only suggests. The order's reservation locks the
        // product rows and allocates only what each warehouse holds then
        // (AllocationPlanStockAllocator). History rows locked here first,
        // inside the web card return's transaction, made that return and
        // another order wait on each other (PostgreSQL 40P01).
        $stock = StockPool::load($recipes, $inventories->modelKeys());

        foreach ($cart->lines->sortBy('id') as $line) {
            $purchasable = $line->purchasable;

            if (! $purchasable instanceof Model) {
                throw new RuntimeException(sprintf(
                    'Cart line [%s] is missing purchasable [%s:%s].',
                    (string) $line->getKey(),
                    (string) $line->purchasable_type,
                    (string) $line->purchasable_id,
                ));
            }

            $remaining = (int) $line->quantity;
            $recipe = $recipes[StockRecipe::key($purchasable->getMorphClass(), (int) $purchasable->getKey())];
            $candidates = $this->candidates($inventories, $recipe, $stock);
            $allocated = 0;
            $fullCandidate = $this->firstFullCandidate($candidates, $remaining);

            if ($fullCandidate !== null) {
                $allocated += $this->addShipmentLine($shipments, $shipmentOrder, $fullCandidate['inventory']->id, $purchasable, $remaining);
                $stock->take($recipe, $fullCandidate['inventory']->id, $remaining);
                $remaining = 0;
            } else {
                foreach ($candidates as $candidate) {
                    if ($remaining <= 0) {
                        break;
                    }

                    $quantity = min($candidate['available'], $remaining);
                    $allocated += $this->addShipmentLine($shipments, $shipmentOrder, $candidate['inventory']->id, $purchasable, $quantity);
                    $stock->take($recipe, $candidate['inventory']->id, $quantity);
                    $remaining -= $quantity;
                }
            }

            if ($remaining > 0 && self::sellsWithoutStock($purchasable)) {
                $fallbackInventory = $inventories->sortByDesc('is_default')->first();

                if ($fallbackInventory instanceof Inventory) {
                    $allocated += $this->addShipmentLine($shipments, $shipmentOrder, $fallbackInventory->id, $purchasable, $remaining);
                    $remaining = 0;
                }
            }

            if ($remaining > 0) {
                throw new InsufficientStockException($purchasable, $allocated, (int) $line->quantity);
            }
        }

        return new AllocationPlan(
            array_map(
                static fn (int $inventoryId): ShipmentDraft => new ShipmentDraft($inventoryId, $shipments[$inventoryId]),
                $shipmentOrder,
            ),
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
     * The warehouses that can give the recipe now, each with the units it can
     * give. A bundle's units ship from one warehouse: each of its components
     * is taken where the bundle is.
     *
     * @param  Collection<int, Inventory>  $inventories
     * @return list<array{inventory: Inventory, available: int}>
     */
    private function candidates(Collection $inventories, StockRecipe $recipe, StockPool $stock): array
    {
        $candidates = [];

        foreach ($inventories as $inventory) {
            $available = $stock->in($recipe, (int) $inventory->id);

            if ($available > 0) {
                $candidates[] = [
                    'inventory' => $inventory,
                    'available' => $available,
                ];
            }
        }

        usort(
            $candidates,
            static function (array $left, array $right): int {
                $defaultComparison = (int) $right['inventory']->is_default <=> (int) $left['inventory']->is_default;

                if ($defaultComparison !== 0) {
                    return $defaultComparison;
                }

                $stockComparison = $right['available'] <=> $left['available'];

                if ($stockComparison !== 0) {
                    return $stockComparison;
                }

                return $left['inventory']->id <=> $right['inventory']->id;
            },
        );

        return $candidates;
    }

    /**
     * @param  list<array{inventory: Inventory, available: int}>  $candidates
     * @return array{inventory: Inventory, available: int}|null
     */
    private function firstFullCandidate(array $candidates, int $quantity): ?array
    {
        foreach ($candidates as $candidate) {
            if ($candidate['available'] >= $quantity) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  array<int, list<array{purchasable_type: string, purchasable_id: int, qty: int}>>  $shipments
     * @param  list<int>  $shipmentOrder
     */
    private function addShipmentLine(array &$shipments, array &$shipmentOrder, int $inventoryId, Model $purchasable, int $quantity): int
    {
        if ($quantity <= 0) {
            return 0;
        }

        if (! array_key_exists($inventoryId, $shipments)) {
            $shipments[$inventoryId] = [];
            $shipmentOrder[] = $inventoryId;
        }

        $shipments[$inventoryId][] = [
            'purchasable_type' => $purchasable->getMorphClass(),
            'purchasable_id' => (int) $purchasable->getKey(),
            'qty' => $quantity,
        ];

        return $quantity;
    }
}
