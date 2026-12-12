<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Account;

use App\Models\User;
use App\Rules\CurrentPasswordWithAttemptLimit;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Shopper\Components\Section;

/**
 * Staff profile. A new sign-in email needs the password, as on the
 * storefront and the app (a session left open must not hand the account
 * over), and is verified again; the old address is warned by User::booted().
 */
class Profile extends \Shopper\Livewire\Components\Account\Profile
{
    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);

        return $schema->components([
            ...$schema->getComponents(),
            Section::make(__('Ganti email'))
                ->aside()
                ->compact()
                ->description(__('Isi kata sandimu bila mengganti email untuk masuk.'))
                ->extraAttributes(['class' => 'sh-section-aside'])
                ->schema([
                    TextInput::make('current_password')
                        ->label(__('Kata sandi saat ini'))
                        ->password()
                        ->autocomplete('current-password')
                        ->dehydrated(false)
                        ->required(fn (Get $get): bool => $this->changesEmail($get('email')))
                        ->rule(new CurrentPasswordWithAttemptLimit($this->staff()), fn (Get $get): bool => $this->changesEmail($get('email'))),
                ]),
        ]);
    }

    public function save(): void
    {
        $user = $this->staff();
        $state = $this->form->getState();

        $user->fill([
            ...$state,
            'email' => User::normalizeEmail((string) $state['email']),
            'avatar_type' => filled($state['avatar_location'] ?? null) ? 'storage' : 'avatar_ui',
        ]);

        $emailChanged = $user->isDirty('email');

        if ($emailChanged) {
            $user->email_verified_at = null;
        }

        $user->save();

        if ($emailChanged) {
            $user->sendEmailVerificationNotification();
        }

        $this->data['current_password'] = null;
        $this->dispatch('profile.updated');

        Notification::make()
            ->title(__('shopper::notifications.users_roles.profile_update'))
            ->success()
            ->send();
    }

    private function changesEmail(mixed $email): bool
    {
        return User::normalizeEmail((string) $email) !== User::normalizeEmail((string) $this->staff()->email);
    }

    private function staff(): User
    {
        /** @var User */
        return $this->getUser();
    }
}
