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
 */
final class CheckoutAllocationContext
{
    private ?AllocationPlan $plan = null;

    /** @var array<string, int> */
    private array $taken = [];

    public function set(AllocationPlan $plan): void
    {
        $this->plan = $plan;
        $this->taken = [];
    }

    public function get(): ?AllocationPlan
    {
        return $this->plan;
    }

    public function clear(): void
    {
        $this->plan = null;
        $this->taken = [];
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
}
