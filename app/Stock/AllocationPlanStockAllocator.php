<?php

declare(strict_types=1);

namespace App\Stock;

use App\DTO\AllocationPlan;
use App\Support\CheckoutAllocationContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Shopper\Cart\Exceptions\InsufficientStockException;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Contracts\StockAllocator;
use Shopper\Core\Models\Contracts\Stockable;
use Shopper\Core\Stock\PriorityStockAllocator;
use Shopper\Core\Stock\StockAllocation;

final readonly class AllocationPlanStockAllocator implements StockAllocator
{
    public function __construct(
        private CheckoutAllocationContext $context,
        private PriorityStockAllocator $fallback,
    ) {}

    /**
     * Checks the order's plan against the stock as it stands, once, before
     * Shopper reserves anything: CreateOrder calls it inside the order's
     * transaction, once StockLock holds every SKU's row and its components'
     * ($recipes, as read then). The plan was made at the shipping step and
     * can be stale (the last unit sold meanwhile, staff lowered the stock).
     *
     * The SKUs take their planned units from each planned warehouse in the
     * order the plan served their lines (StockPool::servingOrder()), on a copy
     * of the stock: a SKU sold without stock (backorder, unless it is a
     * bundle that misses a component) takes them whatever is left, below
     * zero; any other SKU that a planned warehouse cannot give in full
     * refuses the order. So a line sold without stock that the plan
     * served first leaves a line after it short, as the cart says
     * (CartStock), whichever line Shopper reserves first. SKUs that track no
     * stock are skipped, as Shopper skips them.
     *
     * @param  Collection<int, CartLine>  $lines  With their purchasable as read once held
     * @param  array<string, StockRecipe>  $recipes  "type:id" of each SKU whose stock the order moves => its recipe (StockLock::hold())
     *
     * @throws InsufficientStockException
     */
    public static function check(AllocationPlan $plan, Collection $lines, array $recipes): void
    {
        /** @var array<string, array<int, int>> $planned "type:id" => warehouse id => units */
        $planned = [];

        foreach ($plan->shipments as $shipment) {
            foreach ($shipment->lines as $line) {
                $key = StockRecipe::key($line['purchasable_type'], $line['purchasable_id']);
                $planned[$key][$shipment->inventory_id] = ($planned[$key][$shipment->inventory_id] ?? 0) + $line['qty'];
            }
        }

        $lines = $lines->filter(static fn (CartLine $line): bool => $line->purchasable instanceof Model
            && isset($recipes[StockRecipe::key($line->purchasable->getMorphClass(), (int) $line->purchasable->getKey())]));
        $stock = StockPool::load($recipes, array_values(array_unique(array_map(
            static fn ($shipment): int => $shipment->inventory_id,
            $plan->shipments,
        ))));

        foreach (StockPool::servingOrder($lines, $recipes) as $line) {
            $sku = $line->purchasable;
            $key = StockRecipe::key($sku->getMorphClass(), (int) $sku->getKey());
            $withoutStock = (bool) $sku->getAttribute('allow_backorder') && ! $stock->incomplete($recipes[$key]);

            // Two lines of one SKU share its plan entries: they are taken once.
            foreach ($planned[$key] ?? [] as $inventoryId => $units) {
                $available = $stock->in($recipes[$key], $inventoryId);

                if (! $withoutStock && $available < $units) {
                    throw new InsufficientStockException($sku, max(0, $available), $units);
                }

                $stock->take($recipes[$key], $inventoryId, $units);
            }

            unset($planned[$key]);
        }
    }

    /**
     * Allocations follow the checkout's allocation plan (the warehouses the
     * customer was quoted shipping from), which the order checked against
     * the stock under the held rows (check()): the plan's quantities are
     * handed out without reading stock. A product that allows backorders
     * goes below zero in the warehouse whose shipment ships it (Shopper's
     * own backorder branch would take it from the default warehouse, which
     * neither the shipment nor the stock released on cancel point at).
     *
     * Shopper calls this once per cart line, with that line's quantity. Two
     * lines of one product share the product's plan entries: each call takes
     * at most its own quantity from what the earlier calls left
     * (CheckoutAllocationContext counts it), so the plan is reserved once,
     * not once per line.
     *
     * @return array<int, StockAllocation>
     */
    public function allocate(Stockable $product, int $quantity): array
    {
        $plan = $this->context->get();

        if ($plan === null || ! ($product instanceof Model)) {
            return $this->fallback->allocate($product, $quantity);
        }

        $morphClass = $product->getMorphClass();
        $productId = (int) $product->getKey();
        $planned = false;
        $allocations = [];
        $wanted = $quantity;

        foreach ($plan->shipments as $shipmentIndex => $shipmentDraft) {
            foreach ($shipmentDraft->lines as $lineIndex => $line) {
                if ($line['purchasable_type'] !== $morphClass || $line['purchasable_id'] !== $productId) {
                    continue;
                }

                $planned = true;
                $allocatable = min($wanted, (int) $line['qty'] - $this->context->taken($shipmentIndex, $lineIndex));

                if ($allocatable > 0) {
                    $allocations[] = new StockAllocation($shipmentDraft->inventory_id, $allocatable);
                    $this->context->take($shipmentIndex, $lineIndex, $allocatable);
                    $wanted -= $allocatable;
                }
            }
        }

        // A planned product is only ever taken from its planned warehouses
        // (the shipments and their shipping rates are tied to them).
        if ($planned) {
            return $allocations;
        }

        return $this->fallback->allocate($product, $quantity);
    }
}
