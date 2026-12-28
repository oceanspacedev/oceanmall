<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use Filament\Actions\Action;

/** Staff add events by hand only to a parcel no provider tracks (ShipmentAddEvent refuses the others). */
class ShipmentDetail extends \Shopper\Livewire\SlideOvers\ShipmentDetail
{
    use FindsShipmentProvider;

    public function addEventAction(): Action
    {
        $action = parent::addEventAction();

        return $this->providerName() === null ? $action : $action->hidden();
    }
}
