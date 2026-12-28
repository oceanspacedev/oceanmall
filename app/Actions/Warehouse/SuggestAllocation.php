<?php

declare(strict_types=1);

namespace App\Actions\Warehouse;

use App\DTO\AllocationPlan;
use App\DTO\ShipmentDraft;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Shipping\InventoryOrigins;
use App\Shipping\ShippingCapabilities;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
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
        $remainingStock = $this->preloadRemainingStock($inventories, $cart);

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
            $candidates = $this->candidates($inventories, $purchasable, $remainingStock);
            $allocated = 0;
            $fullCandidate = $this->firstFullCandidate($candidates, $remaining);

            if ($fullCandidate !== null) {
                $allocated += $this->addShipmentLine($shipments, $shipmentOrder, $fullCandidate['inventory']->id, $purchasable, $remaining);
                $this->depleteRemainingStock($remainingStock, $fullCandidate['inventory']->id, $purchasable, $remaining);
                $remaining = 0;
            } else {
                foreach ($candidates as $candidate) {
                    if ($remaining <= 0) {
                        break;
                    }

                    $quantity = min($candidate['available'], $remaining);
                    $allocated += $this->addShipmentLine($shipments, $shipmentOrder, $candidate['inventory']->id, $purchasable, $quantity);
                    $this->depleteRemainingStock($remainingStock, $candidate['inventory']->id, $purchasable, $quantity);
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
     * @param  Collection<int, Inventory>  $inventories
     * @param  array<string, int>  $remainingStock
     * @return list<array{inventory: Inventory, available: int}>
     */
    private function candidates(Collection $inventories, Model $purchasable, array &$remainingStock): array
    {
        $candidates = [];

        foreach ($inventories as $inventory) {
            $available = $this->remainingAvailable($remainingStock, $inventory->id, $purchasable);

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
     * Batch-read warehouse stock for every (purchasable, inventory) pair in
     * one unlocked GROUP BY query instead of N_lines * N_warehouses queries.
     *
     * @param  Collection<int, Inventory>  $inventories
     * @return array<string, int>
     */
    private function preloadRemainingStock(Collection $inventories, Cart $cart): array
    {
        $inventoryIds = $inventories->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all();
        if ($inventoryIds === [] || $cart->lines->isEmpty()) {
            return [];
        }

        $byType = [];
        $keys = [];
        foreach ($cart->lines as $line) {
            $purchasable = $line->purchasable;
            if (! $purchasable instanceof Model) {
                continue;
            }
            $type = $purchasable->getMorphClass();
            $id = (int) $purchasable->getKey();
            $byType[$type][$id] = true;
            foreach ($inventoryIds as $invId) {
                $keys[$this->remainingStockKey($invId, $purchasable)] = 0;
            }
        }

        if ($byType === []) {
            return [];
        }

        $cutoff = now()->format('Y-m-d H:i:s');
        $rows = DB::table(shopper_table('inventory_histories'))
            ->selectRaw('inventory_id, stockable_type, stockable_id, SUM(quantity) as aggregate')
            ->where('created_at', '<=', $cutoff)
            ->whereIn('inventory_id', $inventoryIds)
            ->where(static function ($query) use ($byType): void {
                foreach ($byType as $type => $ids) {
                    $query->orWhere(static function ($sub) use ($type, $ids): void {
                        $sub->where('stockable_type', $type)
                            ->whereIn('stockable_id', array_keys($ids));
                    });
                }
            })
            ->groupBy('inventory_id', 'stockable_type', 'stockable_id')
            ->get();

        foreach ($rows as $row) {
            $key = implode(':', [
                (int) $row->inventory_id,
                (string) $row->stockable_type,
                (string) $row->stockable_id,
            ]);
            $keys[$key] = (int) $row->aggregate;
        }

        return $keys;
    }

    /**
     * @param  array<string, int>  $remainingStock
     */
    private function remainingAvailable(array &$remainingStock, int $inventoryId, Model $purchasable): int
    {
        $key = $this->remainingStockKey($inventoryId, $purchasable);

        if (! array_key_exists($key, $remainingStock)) {
            $remainingStock[$key] = $this->stockAt($purchasable, $inventoryId);
        }

        return $remainingStock[$key];
    }

    /**
     * The warehouse's stock of the purchasable, read without a row lock also
     * inside a transaction (Shopper's stockInventory() locks the history rows
     * there). A plan only suggests: the order's reservation locks the product
     * row and then its history rows (LockingStockReserver) and allocates only
     * what the warehouse holds then (AllocationPlanStockAllocator). History
     * rows locked here first, inside the web card return's transaction, made
     * that return and another order wait on each other (PostgreSQL 40P01).
     */
    private function stockAt(Model $purchasable, int $inventoryId): int
    {
        return (int) $purchasable->inventoryHistories()
            ->where('created_at', '<=', now()->format('Y-m-d H:i:s'))
            ->where('inventory_id', $inventoryId)
            ->sum('quantity');
    }

    /**
     * @param  array<string, int>  $remainingStock
     */
    private function depleteRemainingStock(array &$remainingStock, int $inventoryId, Model $purchasable, int $quantity): void
    {
        if ($quantity <= 0) {
            return;
        }

        $remainingStock[$this->remainingStockKey($inventoryId, $purchasable)] -= $quantity;
    }

    private function remainingStockKey(int $inventoryId, Model $purchasable): string
    {
        return implode(':', [
            $inventoryId,
            $purchasable->getMorphClass(),
            (string) $purchasable->getKey(),
        ]);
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
