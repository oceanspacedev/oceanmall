<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use Illuminate\Auth\Access\Response;

/**
 * Shopper's slide-overs ask for edit_orders. Issuing an AWB and recording a
 * parcel's progress is fulfilment work, so they ask for orders.fulfill
 * (manage-order-fulfillment) instead.
 */
trait AuthorizesAsFulfilment
{
    public function authorize(mixed $ability, mixed $arguments = []): Response
    {
        return parent::authorize($ability === 'edit_orders' ? 'manage-order-fulfillment' : $ability, $arguments);
    }
}
