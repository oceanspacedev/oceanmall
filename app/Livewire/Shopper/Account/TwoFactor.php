<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Account;

use App\Models\User;
use App\Support\StaffTwoFactor;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Shopper\Actions\Auth\DisableTwoFactorAuthentication;
use Shopper\Actions\Auth\EnableTwoFactorAuthentication;
use Shopper\Actions\Auth\GenerateNewRecoveryCodes;
use Shopper\Actions\Auth\RecoveryCode;

class TwoFactor extends \Shopper\Livewire\Components\Account\TwoFactor
{
    #[Locked]
    public ?string $displayedAttempt = null;

    /**
     * The vendor action writes the new secret onto the confirmed columns and
     * dispatches TwoFactorAuthenticationEnabled immediately. Staff stay on the
     * previous factor until a code from the new secret is entered, so this
     * session only stores a pending secret. The enabled event and the success
     * toast wait until that promotion.
     */
    #[On('enableTwoFactorAuthentication')]
    public function enableTwoFactorAuthentication(EnableTwoFactorAuthentication $enable): void
    {
        $user = $this->user;

        if (! $user instanceof User) {
            parent::enableTwoFactorAuthentication($enable);

            return;
        }

        if (config('shopper.auth.2fa_enabled')) {
            $this->ensurePasswordIsConfirmed();
        }

        // Confirmed credentials are not copied in here. Reading them before
        // the lock and writing them back would restore a secret or a recovery
        // code another request had already replaced.
        StaffTwoFactor::provision($user);
        $this->showingQrCode = false;
        $this->showingRecoveryCodes = false;
        $this->reloadUser();

        Notification::make()
            ->title('Pindai kode QR dan masukkan kode 6 digit dari autentikator baru untuk menyelesaikan aktivasi.')
            ->warning()
            ->send();
    }

    /**
     * Drops a pending attempt and leaves a confirmed store factor where it is.
     * Disabling that factor is disableTwoFactorAuthentication().
     */
    #[On('cancelPendingStoreEnrolment')]
    public function cancelPendingStoreEnrolment(): void
    {
        $user = $this->user;

        if (! $user instanceof User) {
            return;
        }

        if (config('shopper.auth.2fa_enabled')) {
            $this->ensurePasswordIsConfirmed();
        }

        StaffTwoFactor::locked($user, function (User $locked): void {
            $this->authorizeDisplayedAttempt($locked);
            $locked->forceFill([
                'store_two_factor_pending_secret' => null,
                'store_two_factor_pending_recovery_codes' => null,
            ])->save();
        });

        $user->refresh();
        StaffTwoFactor::finishEnrolmentAttempt($user);
        $this->showingQrCode = false;
        $this->showingRecoveryCodes = false;
        $this->reloadUser();

        Notification::make()
            ->title('Pengaturan autentikator baru dibatalkan.')
            ->warning()
            ->send();
    }

    #[On('disableTwoFactorAuthentication')]
    public function disableTwoFactorAuthentication(DisableTwoFactorAuthentication $disable): void
    {
        $user = $this->user;

        if (! $user instanceof User) {
            parent::disableTwoFactorAuthentication($disable);

            return;
        }

        if (config('shopper.auth.2fa_enabled')) {
            $this->ensurePasswordIsConfirmed();
        }

        $removedConfirmed = StaffTwoFactor::locked($user, function (User $locked) use ($disable): bool {
            if (filled($locked->store_two_factor_secret)) {
                abort_unless(StaffTwoFactor::passed($locked), 403);
                $disable($locked);

                return true;
            }

            $this->authorizeDisplayedAttempt($locked);
            $locked->forceFill([
                'store_two_factor_pending_secret' => null,
                'store_two_factor_pending_recovery_codes' => null,
            ])->save();

            return false;
        });

        if ($removedConfirmed) {
            StaffTwoFactor::clear();
        } else {
            $user->refresh();
            StaffTwoFactor::finishEnrolmentAttempt($user);
        }

        $this->showingQrCode = false;
        $this->showingRecoveryCodes = false;
        $this->reloadUser();

        Notification::make()
            ->title('Autentikasi dua faktor (2FA) telah dinonaktifkan.')
            ->warning()
            ->send();
    }

    #[On('regenerateRecoveryCodes')]
    public function regenerateRecoveryCodes(GenerateNewRecoveryCodes $generate): void
    {
        $user = $this->user;

        if (! $user instanceof User) {
            parent::regenerateRecoveryCodes($generate);

            return;
        }

        if (config('shopper.auth.2fa_enabled')) {
            $this->ensurePasswordIsConfirmed();
        }

        $status = StaffTwoFactor::locked($user, function (User $locked) use ($generate): string {
            if (filled($locked->store_two_factor_pending_secret) && ! filled($locked->store_two_factor_secret)) {
                $this->authorizeDisplayedAttempt($locked);
                $locked->forceFill([
                    'store_two_factor_pending_recovery_codes' => encrypt(json_encode(
                        Collection::times(8, fn (): string => RecoveryCode::generate())->all()
                    )),
                ])->save();

                return 'pending';
            }

            if (! filled($locked->store_two_factor_secret)) {
                return 'none';
            }

            abort_unless(StaffTwoFactor::passed($locked), 403);
            $generate($locked);

            return 'confirmed';
        });

        $this->showingRecoveryCodes = $status === 'confirmed';
        $this->reloadUser();

        if ($status === 'none') {
            return;
        }

        Notification::make()
            ->title('Kode pemulihan 2FA baru telah dibuat.')
            ->success()
            ->send();
    }

    #[On('showRecoveryCodes')]
    public function showRecoveryCodes(): void
    {
        $user = $this->user;

        // The vendor view iterates confirmed recovery codes. A pending enrolment
        // has none yet, and those pending codes must not be shown as proof.
        if ($user instanceof User && ! filled($user->store_two_factor_secret)) {
            if (config('shopper.auth.2fa_enabled')) {
                $this->ensurePasswordIsConfirmed();
            }

            $this->showingRecoveryCodes = false;

            Notification::make()
                ->title('Kode pemulihan tersedia setelah autentikator baru dikonfirmasi.')
                ->warning()
                ->send();

            return;
        }

        abort_if($user instanceof User && ! StaffTwoFactor::passed($user), 403);
        parent::showRecoveryCodes();
    }

    private function authorizeDisplayedAttempt(User $user): void
    {
        abort_unless(StaffTwoFactor::enrolling($user) && $this->displayedAttempt === StaffTwoFactor::attemptId($user), 403);
    }

    /**
     * The account computed property keeps the model loaded at the start of the
     * action. Writes go through a locked copy, so the rendered user has to be
     * read again or the pending banner stays on the previous row.
     */
    private function reloadUser(): void
    {
        if ($this->user instanceof User) {
            $this->user->refresh();
        }
    }

    public function render(): View
    {
        // The vendor block paints a QR from the confirmed secret when this flag
        // is set. Pending disclosure goes through the session-gated helper.
        $this->showingQrCode = false;
        $user = $this->user;
        $this->displayedAttempt = $user instanceof User && StaffTwoFactor::enrolling($user) ? StaffTwoFactor::attemptId($user) : null;
        $canManageConfirmed = $user instanceof User && StaffTwoFactor::passed($user) && StaffTwoFactor::hasConfirmedFactor($user);
        if (! $canManageConfirmed) {
            $this->showingRecoveryCodes = false;
        }

        return view('livewire.shopper.account.two-factor', [
            'canManageConfirmed' => $canManageConfirmed,
            'pendingEnrolment' => $user instanceof User && StaffTwoFactor::hasPendingStoreSecret($user),
            'pendingQrCode' => $user instanceof User ? $user->pendingStoreAuthenticationQrCodeSvg() : null,
        ]);
    }
}
