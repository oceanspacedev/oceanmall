<?php

declare(strict_types=1);

namespace App\DTO;

use JsonSerializable;

final readonly class AllocationPlan implements JsonSerializable
{
    /**
     * @param  list<ShipmentDraft>  $shipments
     * @param  string|null  $bundles  What each bundle among the lines held when the plan was made (StockRecipes::fingerprint(), recorded also for a cart without a bundle); null: not recorded (a checkout plan a release before it stored, or an order's parcels)
     */
    public function __construct(
        public array $shipments,
        public ?string $bundles = null,
    ) {}

    /**
     * The plan as checkout state holds it: the object within the request that
     * made it, its array form once stored as JSON (also a bare list of
     * shipments). Anything else is no plan.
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
        $bundles = $stored['bundles'] ?? null;

        return new self(array_values(array_map(
            static fn (mixed $shipment): ShipmentDraft => ShipmentDraft::fromArray((array) $shipment),
            is_array($shipments) ? $shipments : [],
        )), is_string($bundles) ? $bundles : null);
    }

    /**
     * Whether a stored plan was made for what each bundle among the lines
     * holds in this one. A bundle relinked since, or a SKU made a bundle,
     * ships other goods than the buyer picked the courier for. A plan stored
     * without its bundles (or no plan) cannot tell: the rate checks guard it.
     */
    public function sameBundlesAs(mixed $stored): bool
    {
        $bundles = self::from($stored)?->bundles;

        return $bundles === null || $bundles === $this->bundles;
    }

    /**
     * Stored as JSON (CartCheckout): a plan that recorded no bundles reads
     * back as one.
     *
     * @return array{shipments: list<ShipmentDraft>, bundles?: string}
     */
    public function jsonSerialize(): array
    {
        return $this->bundles === null ? ['shipments' => $this->shipments] : ['shipments' => $this->shipments, 'bundles' => $this->bundles];
    }
}
