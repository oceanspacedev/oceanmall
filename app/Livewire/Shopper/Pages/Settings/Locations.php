<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages\Settings;

use App\Models\AllocationOverrideLog;
use App\Models\OrderShipment;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Livewire\Pages\Settings\Locations\Index;

/**
 * Shopper deletes a location without a look at what refers to it: one an order
 * shipped from answered with a 500, and any other took its stock along.
 */
class Locations extends Index
{
    public function removeAction(): Action
    {
        return parent::removeAction()
            ->modalHeading('Hapus lokasi ini?')
            ->modalDescription('Riwayat stok lokasi ini ikut terhapus.')
            ->action(function (array $arguments): void {
                // Stock and parcels written meanwhile refer to this row: they
                // wait for it, and find it gone or still there with them.
                $refusal = DB::transaction(static function () use ($arguments): ?string {
                    $inventory = Inventory::query()->lockForUpdate()->findOrFail($arguments['id']);
                    $refusal = self::refusal($inventory);

                    if ($refusal === null) {
                        $inventory->delete();
                    }

                    return $refusal;
                });

                if ($refusal !== null) {
                    Notification::make()->title('Lokasi tidak dihapus.')->body($refusal)->danger()->send();

                    return;
                }

                Notification::make()->title('Lokasi dihapus.')->success()->send();
                $this->dispatch('$refresh');
            });
    }

    private static function refusal(Inventory $inventory): ?string
    {
        $id = $inventory->id;

        return match (true) {
            (bool) $inventory->is_default => 'Ini lokasi utama toko. Jadikan lokasi lain sebagai yang utama dulu.',
            self::holdsStock($id) => 'Lokasi ini masih menyimpan stok. Pindahkan atau kosongkan stoknya dulu.',
            OrderShipment::query()->where('inventory_id', $id)->exists(),
            AllocationOverrideLog::query()->where('from_inventory_id', $id)->orWhere('to_inventory_id', $id)->exists() => 'Ada pesanan yang tercatat di lokasi ini. Biarkan stoknya kosong: tidak ada pesanan baru yang dikirim dari sini.',
            default => null,
        };
    }

    /** Per product: one sold below zero would hide what another still has. */
    private static function holdsStock(int $inventoryId): bool
    {
        return InventoryHistory::query()
            ->select(['stockable_type', 'stockable_id'])
            ->where('inventory_id', $inventoryId)
            ->groupBy('stockable_type', 'stockable_id')
            ->havingRaw('sum(quantity) <> 0')
            ->exists();
    }
}
