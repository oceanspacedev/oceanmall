<?php

declare(strict_types=1);

namespace App\Support;

use App\DTO\AllocationPlan;

/**
 * The allocation plan of the order being written, and how much of each plan
 * entry the order's lines have reserved so far.
 *
 * Shopper reserves stock once per cart line, so two lines of one product
 * call the allocator twice: each call takes only what is left of the
 * product's entries, and the plan as a whole is reserved exactly once.
 *
 * Shopper reserves the lines in the order the database returns them, the
 * plan served them in StockPool::servingOrder(). What a line sold without
 * stock reserved is recorded (lend()), so a line the plan served before it
 * still finds those units (lentAfter()), as it did in the plan.
 */
final class CheckoutAllocationContext
{
    private ?AllocationPlan $plan = null;

    /** @var array<string, int> */
    private array $taken = [];

    /** @var array<string, int> "type:id" of each SKU => its place in the serving order */
    private array $served = [];

    /** @var array<int, array<string, int>> inventory id => "type:id" => units reserved without stock */
    private array $lent = [];

    /**
     * @param  list<string>  $serving  "type:id" of the cart's SKUs in the order the plan served them
     */
    public function set(AllocationPlan $plan, array $serving = []): void
    {
        $this->plan = $plan;
        $this->taken = [];
        $this->served = array_flip(array_values(array_unique($serving)));
        $this->lent = [];
    }

    public function get(): ?AllocationPlan
    {
        return $this->plan;
    }

    public function clear(): void
    {
        $this->plan = null;
        $this->taken = [];
        $this->served = [];
        $this->lent = [];
    }

    /**
     * Units of the plan entry (shipment index, line index) reserved so far.
     */
    public function taken(int $shipment, int $line): int
    {
        return $this->taken[$shipment.':'.$line] ?? 0;
    }

    public function take(int $shipment, int $line, int $quantity): void
    {
        $this->taken[$shipment.':'.$line] = $this->taken($shipment, $line) + $quantity;
    }

    /** A line of the SKU sold without stock reserved $quantity units in the warehouse. */
    public function lend(int $inventoryId, string $sku, int $quantity): void
    {
        $this->lent[$inventoryId][$sku] = ($this->lent[$inventoryId][$sku] ?? 0) + $quantity;
    }

    /**
     * What lines sold without stock that the plan served after the SKU have
     * reserved in the warehouse so far.
     *
     * @return array<string, int> "type:id" => units
     */
    public function lentAfter(string $sku, int $inventoryId): array
    {
        $place = $this->served[$sku] ?? count($this->served);

        return array_filter(
            $this->lent[$inventoryId] ?? [],
            fn (string $other): bool => ($this->served[$other] ?? count($this->served)) > $place,
            ARRAY_FILTER_USE_KEY,
        );
    }
}
