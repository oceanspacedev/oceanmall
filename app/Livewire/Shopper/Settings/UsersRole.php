<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Settings;

use Filament\Actions\DeleteAction;
use Filament\Tables\Table;
use Shopper\Models\Contracts\ShopperUser;

class UsersRole extends \Shopper\Livewire\Components\Settings\Team\UsersRole
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->recordActions([
                DeleteAction::make('delete')
                    ->authorize(static fn (ShopperUser $record): bool => (bool) shopper()->auth()->user()?->isAdmin() && ! $record->isAdmin())
                    ->label(__('shopper::forms.actions.delete'))
                    ->visible(static fn (ShopperUser $record): bool => (bool) shopper()->auth()->user()?->isAdmin() && ! $record->isAdmin())
                    ->successNotificationTitle(__('shopper::notifications.users_roles.admin_deleted')),
            ]);
    }
}
