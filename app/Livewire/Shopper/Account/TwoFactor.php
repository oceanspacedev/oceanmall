<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Account;

use App\Models\User;
use App\Support\StaffTwoFactor;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\On;
use Shopper\Actions\Auth\DisableTwoFactorAuthentication;
use Shopper\Actions\Auth\EnableTwoFactorAuthentication;

class TwoFactor extends \Shopper\Livewire\Components\Account\TwoFactor
{
    #[On('enableTwoFactorAuthentication')]
    public function enableTwoFactorAuthentication(EnableTwoFactorAuthentication $enable): void
    {
        parent::enableTwoFactorAuthentication($enable);

        // The secret is saved before any code is entered. This session may see
        // the QR on the challenge; it is not a passed second factor.
        if ($this->user instanceof User) {
            StaffTwoFactor::markEnrolment($this->user);
        }
        $this->tellSetupNotice();
    }

    #[On('disableTwoFactorAuthentication')]
    public function disableTwoFactorAuthentication(DisableTwoFactorAuthentication $disable): void
    {
        parent::disableTwoFactorAuthentication($disable);
        StaffTwoFactor::clear();
        $this->tellSetupNotice();
    }

    private function tellSetupNotice(): void
    {
        $this->dispatch('two-factor-required', required: $this->user instanceof User && StaffTwoFactor::mustEnrol($this->user));
    }

    public function render(): View
    {
        return view('livewire.shopper.account.two-factor', [
            'enrolling' => $this->user instanceof User && StaffTwoFactor::enrolling($this->user),
        ]);
    }
}
