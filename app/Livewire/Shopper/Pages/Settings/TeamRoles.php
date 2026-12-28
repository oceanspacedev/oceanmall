<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages\Settings;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Shopper\Livewire\Pages\Settings\Team\RolePermission;

class TeamRoles extends RolePermission
{
    public function deleteAction(): Action
    {
        $protected = $this->isBuiltInRole();

        return parent::deleteAction()
            ->authorize(fn (): bool => (bool) shopper()->auth()->user()?->isAdmin()
                && ! $protected
                && (bool) $this->role->can_be_removed)
            ->visible(fn (): bool => (bool) shopper()->auth()->user()?->isAdmin()
                && ! $protected
                && (bool) $this->role->can_be_removed);
    }

    public function generatePermissionsAction(): Action
    {
        return parent::generatePermissionsAction()
            ->authorize(static fn (): bool => (bool) shopper()->auth()->user()?->isAdmin())
            ->visible(static fn (): bool => (bool) shopper()->auth()->user()?->isAdmin());
    }

    public function createPermissionAction(): Action
    {
        return parent::createPermissionAction()
            ->authorize(static fn (): bool => (bool) shopper()->auth()->user()?->isAdmin())
            ->visible(static fn (): bool => (bool) shopper()->auth()->user()?->isAdmin());
    }

    public function save(): void
    {
        $this->authorize('access_setting');
        abort_unless((bool) shopper()->auth()->user()?->isAdmin(), 403);

        $state = $this->form->getState();

        if ($this->isBuiltInRole()) {
            $state['name'] = $this->role->name;
        }

        $this->role->update($state);

        Notification::make()
            ->body(__('shopper::notifications.update', ['item' => __('shopper::pages/settings/staff.role')]))
            ->success()
            ->send();
    }

    private function isBuiltInRole(): bool
    {
        return in_array($this->role->name, [
            (string) config('shopper.admin.roles.admin', 'administrator'),
            (string) config('shopper.admin.roles.manager', 'manager'),
            (string) config('shopper.admin.roles.user', 'user'),
        ], true);
    }
}
