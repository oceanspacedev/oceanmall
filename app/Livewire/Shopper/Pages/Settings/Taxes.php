<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages\Settings;

/**
 * Shopper's tax forms return to this page with the zone they saved as "zone", which the page reads as
 * "tax-zone": the zone just made was not the one shown.
 */
class Taxes extends \Shopper\Livewire\Pages\Settings\Taxes
{
    public function mount(): void
    {
        parent::mount();

        $this->currentTaxZoneId ??= request()->integer('zone') ?: null;
    }
}
