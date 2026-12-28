<?php

declare(strict_types=1);

namespace App\Shipping;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Shopper\Core\Models\Inventory;

/**
 * Warehouses the selling shipping provider cannot quote or collect from: a
 * configured driver needs their pin point (RequiresCoordinates) and they have
 * none. Checkout then offers no courier for a cart that ships from one, so
 * staff are told on the cpanel dashboard, on the location form and by
 * `providers:status` instead of only in the log.
 */
final readonly class WarehousePinPoints
{
    public function __construct(private ShippingCapabilities $capabilities) {}

    /** The selling provider quotes and collects by warehouse coordinates. */
    public function required(): bool
    {
        return $this->capabilities->requiresCoordinates();
    }

    /**
     * Warehouses without a pin point, when one is needed.
     *
     * @return Collection<int, Inventory>
     */
    public function missing(): Collection
    {
        if (! $this->required()) {
            return collect();
        }

        return Inventory::query()
            ->where(static fn ($query) => $query->whereNull('latitude')->orWhereNull('longitude'))
            ->orderBy('id')
            ->get()
            ->values();
    }

    public static function has(?Model $warehouse): bool
    {
        return $warehouse !== null
            && is_numeric($warehouse->getAttribute('latitude'))
            && is_numeric($warehouse->getAttribute('longitude'));
    }
}
