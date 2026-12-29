<?php

declare(strict_types=1);

namespace App\Livewire\Shopper;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Models\OrderItem;
use Shopper\Livewire\Components\Orders\OrderItems as ShopperOrderItems;

/**
 * Shopper keeps an item's fulfilment badge ("Menunggu") when the order is
 * cancelled, as if its goods were still to be packed: it is left out there.
 * Our view writes product names out instead of cutting them on a phone.
 */
final class OrderItems extends ShopperOrderItems
{
    public function render(): View
    {
        // The order page asked only on its first load: an update replays this panel's snapshot.
        abort_unless(Auth::user()?->isAdmin() || Gate::allows('read_orders'), 403);

        $view = parent::render();

        if ($this->order->status === OrderStatus::Cancelled) { // @phpstan-ignore property.notFound
            collect($view->getData()['items']->items())
                ->each(static fn (OrderItem $item) => $item->setAttribute('fulfillment_status', null));
        }

        return view('livewire.shopper.order-items', $view->getData());
    }
}
