<?php

declare(strict_types=1);

namespace App\Livewire\Shopper;

use App\Stock\BundleContents;
use App\Stock\StockRecipe;
use App\Support\BundleContentsText;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Models\OrderItem;
use Shopper\Livewire\Components\Orders\OrderItems as ShopperOrderItems;

/**
 * Shopper keeps an item's fulfilment badge ("Menunggu") when the order is
 * cancelled, as if its goods were still to be packed: it is left out there.
 * Our view writes product names out instead of cutting them on a phone, and
 * the contents of a bundle line under it, as the order was sold.
 */
final class OrderItems extends ShopperOrderItems
{
    public function render(): View
    {
        // The order page asked only on its first load: an update replays this panel's snapshot.
        abort_unless(Auth::user()?->isAdmin() || Gate::allows('read_orders'), 403);

        $view = parent::render();

        $items = collect($view->getData()['items']->items());

        if ($this->order->status === OrderStatus::Cancelled) { // @phpstan-ignore property.notFound
            $items->each(static fn (OrderItem $item) => $item->setAttribute('fulfillment_status', null));
        }

        $sold = BundleContents::ofOrders([$this->order->id])[$this->order->id] ?? []; // @phpstan-ignore property.notFound
        $contents = $items
            ->filter(static fn (OrderItem $item): bool => isset($sold[StockRecipe::key((string) $item->product_type, (int) $item->product_id)]))
            ->mapWithKeys(static fn (OrderItem $item): array => [
                $item->id => BundleContentsText::lines($sold[StockRecipe::key((string) $item->product_type, (int) $item->product_id)], (int) $item->quantity),
            ])
            ->all();

        return view('livewire.shopper.order-items', [...$view->getData(), 'contents' => $contents]);
    }
}
