<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Settings;

use Filament\Notifications\Notification;
use Shopper\Livewire\Components\Settings\Team\Permissions;
use Shopper\Models\Permission;

class TeamPermissions extends Permissions
{
    private const array GROUPS = [
        'orders' => 'Pesanan',
        'finance' => 'Keuangan',
        'system' => 'Sistem',
        'brands' => 'Merek',
        'categories' => 'Kategori',
        'collections' => 'Koleksi',
        'customers' => 'Pelanggan',
        'discounts' => 'Diskon',
        'products' => 'Produk',
    ];

    /** The heading of a group: ours for the groups Shopper seeds, else the name staff gave it. */
    public static function groupName(string $group): string
    {
        return self::GROUPS[$group] ?? ($group !== '' ? $group : (string) __('shopper::pages/settings/staff.custom_permission'));
    }

    public function togglePermission(int $id): void
    {
        $this->authorize('access_setting');
        abort_unless((bool) shopper()->auth()->user()?->isAdmin(), 403);

        if ($this->role->name === (string) config('shopper.admin.roles.user', 'user')) {
            Notification::make()
                ->title('Peran pelanggan tidak dapat diberikan izin panel staf.')
                ->danger()
                ->send();

            return;
        }

        parent::togglePermission($id);
    }

    public function removePermission(int $id): void
    {
        $this->authorize('access_setting');
        abort_unless((bool) shopper()->auth()->user()?->isAdmin(), 403);

        $permission = Permission::query()->find($id);
        if ($permission !== null && ! $permission->can_be_removed) {
            Notification::make()
                ->title('Permission sistem bawaan tidak dapat dihapus.')
                ->danger()
                ->send();

            return;
        }

        parent::removePermission($id);
    }
}
