<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use App\Http\Controllers\Cpanel\WarehouseDocsController;
use App\Support\BulkShipmentLabels;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Js;
use Shopper\Core\Models\Order;

/** Prints the courier labels or the pick list of the orders ticked in a list, and says which of them it leaves out. */
trait PrintsWarehouseDocuments
{
    /** @param  Collection<int, mixed>  $orderIds */
    private function printPickList(Collection $orderIds): void
    {
        Gate::authorize('print-shipment-label');

        $ids = $orderIds->filter()->unique()->values();

        if ($ids->isEmpty() || $this->refusesSoMany($ids)) {
            return;
        }

        $this->redirect(route('shopper.orders.warehouse.pick-list', ['orders' => $ids->implode(','), 'download' => 1]));
    }

    /** @param  Collection<int, mixed>  $orderIds */
    private function printBulkLabels(Collection $orderIds): void
    {
        Gate::authorize('print-shipment-label');

        $ids = $orderIds->filter()->unique()->values();

        if ($this->refusesSoMany($ids)) {
            return;
        }

        $result = resolve(BulkShipmentLabels::class)->handle(Order::query()->whereIn('id', $ids)->orderBy('id')->get());

        if ($result['refusal'] !== null) {
            Notification::make()->title('Tidak ada stiker yang bisa dicetak.')->body($result['refusal'])->danger()->send();

            return;
        }

        if ($result['skipped'] !== []) {
            Notification::make()
                ->title(count($result['skipped']).' pesanan tidak ikut dicetak karena resinya belum ada.')
                ->body(implode(', ', $result['skipped']))
                ->warning()
                ->persistent()
                ->send();
        }

        // Not a Livewire redirect: that would hold the notice back until the next page.
        $url = route('shopper.orders.warehouse.bulk-labels', ['orders' => $ids->implode(','), 'download' => 1]);
        $this->js('window.location.assign('.Js::from($url)->toHtml().')');
    }

    /** @param  Collection<int, mixed>  $ids */
    private function refusesSoMany(Collection $ids): bool
    {
        if ($ids->count() <= WarehouseDocsController::MAX_ORDERS) {
            return false;
        }

        Notification::make()
            ->title('Paling banyak '.WarehouseDocsController::MAX_ORDERS.' pesanan sekali cetak.')
            ->body("Anda memilih {$ids->count()} pesanan. Cetak bertahap.")
            ->danger()
            ->send();

        return true;
    }
}
