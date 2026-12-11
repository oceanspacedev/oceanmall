<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Account;

use App\Models\User;
use App\Support\StaffTwoFactor;
use Filament\Notifications\Notification;
use Livewire\Attributes\On;
use Shopper\Actions\Auth\DisableTwoFactorAuthentication;
use Shopper\Actions\Auth\EnableTwoFactorAuthentication;
use Shopper\Actions\Auth\GenerateNewRecoveryCodes;

class TwoFactor extends \Shopper\Livewire\Components\Account\TwoFactor
{
    #[On('enableTwoFactorAuthentication')]
    public function enableTwoFactorAuthentication(EnableTwoFactorAuthentication $enable): void
    {
        parent::enableTwoFactorAuthentication($enable);

        // Set up inside a session /cpanel already admitted: it counts as passed.
        if ($this->user instanceof User) {
            StaffTwoFactor::markPassed($this->user);
        }

        Notification::make()
            ->title('Autentikasi dua faktor (2FA) telah diaktifkan. Simpan kode pemulihan dengan aman.')
            ->success()
            ->send();
    }

    #[On('disableTwoFactorAuthentication')]
    public function disableTwoFactorAuthentication(DisableTwoFactorAuthentication $disable): void
    {
        parent::disableTwoFactorAuthentication($disable);

        Notification::make()
            ->title('Autentikasi dua faktor (2FA) telah dinonaktifkan.')
            ->warning()
            ->send();
    }

    #[On('regenerateRecoveryCodes')]
    public function regenerateRecoveryCodes(GenerateNewRecoveryCodes $generate): void
    {
        parent::regenerateRecoveryCodes($generate);

        Notification::make()
            ->title('Kode pemulihan 2FA baru telah dibuat.')
            ->success()
            ->send();
    }
}
