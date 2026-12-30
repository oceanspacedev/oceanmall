<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Products;

use App\Actions\Cpanel\ProcessReturnRequest;
use App\Actions\Product\SaveBundle;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;

/**
 * How the cpanel stock history reads a row. The stored event and note stay as
 * written: ProcessReturnRequest and FinanceReportService read `rma_restock`,
 * scripts/qa/reconcile.php reads `payment_expired`, and Shopper stored its own
 * events as text translated in the locale of the moment (English or Indonesian).
 */
final class StockHistory
{
    /** Shopper's events, stored as the translation of these keys. */
    private const array SHOPPER_EVENTS = [
        'shopper-core::status.stock.reserved',
        'shopper-core::status.stock.cancelled',
        'shopper::pages/products.inventory.initial',
        'shopper::pages/products.inventory.add',
        'shopper::pages/products.inventory.remove',
    ];

    private const string OVERRIDE_RESTORE_NOTE = 'Restore stock at source inventory after allocation override';

    private const string OVERRIDE_DEBIT_NOTE = 'Debit stock at destination inventory after allocation override';

    /** @var list<string> `bundle`: the bundle a component's row moved for (AppServiceProvider) */
    public const array RELATIONS = ['inventory', 'user.roles', 'user.permissions', 'reference', 'bundle'];

    public static function event(InventoryHistory $row): string
    {
        $event = (string) $row->event;

        $label = match ($event) {
            // Written by ReleaseOrderShipmentStock whenever an order is cancelled,
            // by the customer, by staff or because it was not paid in time.
            'payment_expired' => 'Kembali dari pesanan batal',
            ProcessReturnRequest::RESTOCK_EVENT => 'Retur masuk stok',
            'allocation_override_restore' => 'Pindah gudang: stok kembali',
            'allocation_override_debit' => 'Pindah gudang: stok dipakai',
            SaveBundle::OWN_STOCK_CLEARED_EVENT => 'Stok sendiri dikosongkan: jadi paket',
            default => null,
        };

        if ($label !== null) {
            return $label;
        }

        foreach (self::SHOPPER_EVENTS as $key) {
            if (in_array($event, [__($key, [], 'en'), __($key, [], 'id')], true)) {
                return __($key);
            }
        }

        return $event !== '' ? $event : '-';
    }

    /**
     * A component's row also says which bundle it was sold in (App\Stock\StockMovements).
     */
    public static function note(InventoryHistory $row): ?string
    {
        $note = self::ownNote($row);

        if ($row->getAttribute('bundle_id') === null) {
            return $note;
        }

        $bundle = $row->getRelationValue('bundle');
        $sku = $bundle instanceof Model ? trim((string) ($bundle->getAttribute('sku') ?: $bundle->getAttribute('name'))) : '';
        $sold = $sku !== '' ? 'Isi paket '.$sku : 'Isi paket yang sudah dihapus';

        return $note !== null ? $note.' ('.lcfirst($sold).')' : $sold;
    }

    private static function ownNote(InventoryHistory $row): ?string
    {
        $description = trim((string) $row->description);
        $order = $row->reference instanceof Order ? 'Pesanan '.$row->reference->number : null;

        if ($row->event === 'payment_expired') {
            return ($order ?? 'Pesanan').' dibatalkan';
        }

        foreach ([self::OVERRIDE_RESTORE_NOTE, self::OVERRIDE_DEBIT_NOTE] as $englishNote) {
            if (str_starts_with($description, $englishNote)) {
                $reason = trim(substr($description, strlen($englishNote)));

                return trim(($order !== null ? $order.': ' : '').'alokasi gudang dipindah staf '.$reason);
            }
        }

        return $description !== '' ? $description : $order;
    }

    /**
     * Stock moves by its own sign: "+3" in, "-1" out. A bundle's row moves
     * none of its own stock: it shows the bundles moved, its components' rows
     * the units they gave.
     */
    public static function movement(InventoryHistory $row): string
    {
        $bundles = $row->getAttribute('bundle_id') === null ? $row->getAttribute('bundle_units') : null;
        $quantity = $bundles !== null ? (int) $bundles : (int) $row->quantity;
        $movement = $quantity > 0 ? '+'.$quantity : (string) $quantity;

        return $bundles !== null ? $movement.' paket' : $movement;
    }

    /**
     * The staff member who moved the stock. A reservation stores the customer
     * who ordered as its user; a customer is never named as staff.
     */
    public static function staff(InventoryHistory $row): ?string
    {
        $user = $row->user;

        if (! $user instanceof User) {
            return null;
        }

        if ($user->isAdmin() || $user->isManager()) {
            return $user->full_name;
        }

        try {
            return $user->hasPermissionTo('access_dashboard') ? $user->full_name : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
