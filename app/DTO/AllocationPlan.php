<?php

declare(strict_types=1);

namespace App\DTO;

final readonly class AllocationPlan
{
    /**
     * @param  list<ShipmentDraft>  $shipments
     */
    public function __construct(
        public array $shipments,
    ) {}

    /**
     * The plan as checkout state holds it: the object within the request that
     * made it, its array form once the JSON session stored it (also a bare list
     * of shipments). Anything else is no plan.
     */
    public static function from(mixed $stored): ?self
    {
        if ($stored instanceof self) {
            return $stored;
        }

        if (! is_array($stored)) {
            return null;
        }

        $shipments = $stored['shipments'] ?? $stored;

        return new self(array_values(array_map(
            static fn (mixed $shipment): ShipmentDraft => ShipmentDraft::fromArray((array) $shipment),
            is_array($shipments) ? $shipments : [],
        )));
    }
}
