<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Settings;

use Filament\Notifications\Notification;
use Shopper\Models\Permission;

class TeamPermissions extends \Shopper\Livewire\Components\Settings\Team\Permissions
{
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
