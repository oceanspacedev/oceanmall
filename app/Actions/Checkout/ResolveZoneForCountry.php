<?php

declare(strict_types=1);

namespace App\Actions\Checkout;

use Shopper\Core\Models\Zone;

final class ResolveZoneForCountry
{
    /**
     * The enabled zone that serves the country now: staff switching a zone
     * off or taking the country out of it stops quotes, payment methods and
     * orders at once, including for a checkout reviewed before.
     */
    public function handle(int $countryId): ?Zone
    {
        return Zone::query()
            ->whereHas('countries', fn ($q) => $q->where('id', $countryId))
            ->where('is_enabled', true)
            ->first();
    }
}
