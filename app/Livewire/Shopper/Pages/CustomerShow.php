<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use App\Http\Middleware\EnsureCpanelIsStaffOnly;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Mckenziearts\Icons\Untitledui\Enums\Untitledui;
use Shopper\Livewire\Pages\Customers\Show;

/**
 * The customer page with a switch to suspend the account: it is signed out on
 * every device at once and cannot sign in again until staff lift it
 * (User::booted(), ActiveAccountUserProvider). Orders already placed go on.
 * A staff account is suspended on the team page, under its own rules.
 */
class CustomerShow extends Show
{
    public function toggleSuspensionAction(): Action
    {
        $suspended = $this->account()->isSuspended();

        return Action::make('toggleSuspension')
            ->label($suspended ? 'Aktifkan kembali' : 'Tangguhkan')
            ->icon($suspended ? Untitledui::UserCheck02 : Untitledui::SlashCircle01)
            ->color($suspended ? 'success' : 'warning')
            ->authorize('edit_customers')
            ->visible($this->canBeSuspended())
            ->requiresConfirmation()
            ->modalHeading($suspended ? 'Aktifkan kembali pelanggan ini?' : 'Tangguhkan pelanggan ini?')
            ->modalDescription($suspended
                ? 'Pelanggan bisa masuk dan berbelanja lagi.'
                : 'Pelanggan langsung keluar dari semua perangkat dan tidak bisa masuk sampai diaktifkan kembali. Pesanan yang sudah dibuat tetap diproses.')
            ->modalSubmitActionLabel($suspended ? 'Ya, aktifkan' : 'Ya, tangguhkan')
            ->action(function () use ($suspended): void {
                $this->authorize('edit_customers');
                abort_unless($this->canBeSuspended(), 403);

                $customer = $this->account();
                $suspended ? $customer->unsuspend() : $customer->suspend();

                Notification::make()
                    ->title($suspended ? 'Akun pelanggan diaktifkan kembali.' : 'Akun pelanggan ditangguhkan dan sesinya diakhiri.')
                    ->success()
                    ->send();
            });
    }

    public function render(): View
    {
        return view('livewire.shopper.pages.customer-show')
            ->title(__('shopper::forms.actions.show_label', ['label' => $this->account()->full_name]));
    }

    /** Neither an anonymized account, which belongs to no one, nor staff. */
    private function canBeSuspended(): bool
    {
        return ! $this->account()->isAnonymized() && ! EnsureCpanelIsStaffOnly::hasStaffRole($this->account());
    }

    private function account(): User
    {
        /** @var User $customer */
        $customer = $this->customer;

        return $customer;
    }
}
