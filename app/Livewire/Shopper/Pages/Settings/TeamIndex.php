<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages\Settings;

use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Table;
use Livewire\Attributes\On;
use Mckenziearts\Icons\Untitledui\Enums\Untitledui;
use Shopper\Livewire\Pages\Settings\Team\Index;
use Shopper\Models\Contracts\ShopperUser;

class TeamIndex extends Index
{
    public function createRoleAction(): Action
    {
        return parent::createRoleAction()
            ->authorize(static fn (): bool => (bool) shopper()->auth()->user()?->isAdmin())
            ->visible(static fn (): bool => (bool) shopper()->auth()->user()?->isAdmin());
    }

    /** A member added in the slide-over is listed at once. */
    #[On('teamUpdate')]
    public function showAddedMember(): void
    {
        $this->flushCachedTableRecords();
    }

    public function table(Table $table): Table
    {
        $userModel = config('auth.providers.users.model');
        $customerRole = (string) config('shopper.admin.roles.user', 'user');
        $adminRole = (string) config('shopper.admin.roles.admin', 'administrator');

        return $table
            ->query(
                $userModel::query()
                    ->with('roles')
                    ->whereHas('roles', static fn ($query) => $query->where('name', '<>', $customerRole)),
            )
            ->columns([
                ViewColumn::make('full_name')
                    ->label(__('shopper::forms.label.full_name'))
                    ->view('shopper::livewire.tables.cells.administrators.name'),
                TextColumn::make('email')
                    ->label(__('shopper::forms.label.email'))
                    ->icon(static fn (ShopperUser $record): BackedEnum => $record->email_verified_at
                        ? Untitledui::CheckVerified02
                        : Untitledui::AlertCircle)
                    ->iconColor(static fn (ShopperUser $record): string => $record->email_verified_at ? 'success' : 'danger'),
                TextColumn::make('roles_label')
                    ->label(__('shopper::forms.label.role'))
                    ->state(static function (ShopperUser $record): string {
                        if (! $record instanceof User) {
                            return '-';
                        }

                        $labels = $record->roles
                            ->map(static fn ($role): string => ucwords((string) ($role->display_name ?: $role->name)))
                            ->filter(static fn (string $label): bool => $label !== '')
                            ->all();

                        return $labels !== [] ? implode(', ', $labels) : '-';
                    }),
                TextColumn::make('two_factor_state')
                    ->label('2FA')
                    ->badge()
                    ->state(static function (ShopperUser $record): string {
                        return (filled($record->store_two_factor_secret ?? null) || filled($record->two_factor_confirmed_at ?? null))
                            ? 'Aktif'
                            : 'Nonaktif';
                    })
                    ->color(static fn (string $state): string => $state === 'Aktif' ? 'success' : 'gray'),
                TextColumn::make('suspended_state')
                    ->label('Status')
                    ->badge()
                    ->state(static fn (ShopperUser $record): string => $record instanceof User && $record->isSuspended() ? 'Disuspend' : 'Aktif')
                    ->color(static fn (string $state): string => $state === 'Disuspend' ? 'danger' : 'success'),
            ])
            ->recordActions([
                Action::make('toggle_suspend')
                    ->label(static fn (ShopperUser $record): string => $record instanceof User && $record->isSuspended() ? 'Aktifkan' : 'Suspend')
                    ->color(static fn (ShopperUser $record): string => $record instanceof User && $record->isSuspended() ? 'success' : 'warning')
                    ->authorize(static fn (ShopperUser $record): bool => (bool) shopper()->auth()->user()?->isAdmin()
                        && (int) $record->getKey() !== (int) shopper()->auth()->id())
                    ->visible(static fn (ShopperUser $record): bool => (bool) shopper()->auth()->user()?->isAdmin()
                        && (int) $record->getKey() !== (int) shopper()->auth()->id())
                    ->requiresConfirmation()
                    ->action(static function (ShopperUser $record) use ($adminRole): void {
                        abort_unless((bool) shopper()->auth()->user()?->isAdmin(), 403);

                        if (! $record instanceof User) {
                            return;
                        }

                        if ($record->isSuspended()) {
                            $record->unsuspend();
                            Notification::make()->title('Akun staf diaktifkan kembali.')->success()->send();

                            return;
                        }

                        if ($record->isAdmin()) {
                            $otherActiveAdmins = User::query()
                                ->whereNull('suspended_at')
                                ->whereKeyNot($record->getKey())
                                ->whereHas('roles', static fn ($q) => $q->where('name', $adminRole))
                                ->exists();

                            if (! $otherActiveAdmins) {
                                Notification::make()
                                    ->title('Minimal satu administrator aktif harus tetap tersedia.')
                                    ->danger()
                                    ->send();

                                return;
                            }
                        }

                        $record->suspend();
                        Notification::make()->title('Akun staf disuspend dan sesi dicabut.')->warning()->send();
                    }),
                DeleteAction::make('delete')
                    ->icon(Untitledui::Trash03)
                    ->iconButton()
                    ->label(__('shopper::forms.actions.delete'))
                    ->authorize(static fn (ShopperUser $record): bool => (bool) shopper()->auth()->user()?->isAdmin() && ! $record->isAdmin())
                    ->visible(static fn (ShopperUser $record): bool => (bool) shopper()->auth()->user()?->isAdmin() && ! $record->isAdmin())
                    ->successNotificationTitle(__('shopper::notifications.users_roles.admin_deleted')),
            ]);
    }
}
