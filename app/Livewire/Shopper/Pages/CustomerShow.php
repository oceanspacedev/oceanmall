<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use App\Http\Middleware\EnsureCpanelIsStaffOnly;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Mckenziearts\Icons\Untitledui\Enums\Untitledui;
use Shopper\Livewire\Pages\Customers\Show;

/**
 * The customer page with a button to suspend the account: it is signed out on
 * every device at once and cannot sign in again until staff lift it
 * (User::booted(), ActiveAccountUserProvider). Orders already placed go on.
 * A staff account is suspended on the team page, under its own rules, and is
 * never anonymized here, also when it holds the customer role too.
 */
class CustomerShow extends Show
{
    public function suspendAction(): Action
    {
        return $this->suspensionAction('suspend')
            ->label('Tangguhkan')
            ->icon(Untitledui::SlashCircle01)
            ->color('gray')
            ->modalHeading('Tangguhkan pelanggan ini?')
            ->modalDescription('Pelanggan langsung keluar dari semua perangkat dan tidak bisa masuk sampai diaktifkan kembali. Pesanan yang sudah dibuat tetap diproses.')
            ->modalSubmitActionLabel('Ya, tangguhkan')
            ->action(fn () => $this->setSuspended(true, 'Akun pelanggan ditangguhkan dan sesinya diakhiri.'));
    }

    public function reactivateAction(): Action
    {
        return $this->suspensionAction('reactivate')
            ->label('Aktifkan kembali')
            ->icon(Untitledui::UserCheck02)
            ->color('primary')
            ->modalHeading('Aktifkan kembali pelanggan ini?')
            ->modalDescription('Pelanggan bisa masuk dan berbelanja lagi.')
            ->modalSubmitActionLabel('Ya, aktifkan')
            ->action(fn () => $this->setSuspended(false, 'Akun pelanggan diaktifkan kembali.'));
    }

    /** Shopper's anonymize, which asked only for the permission. */
    public function anonymizeAction(): Action
    {
        return parent::anonymizeAction()
            ->visible(fn (): bool => shopper()->auth()->user()->can('delete_customers') && $this->isCustomerOnly())
            ->before(fn () => abort_unless($this->isCustomerOnly(), 403));
    }

    public function render(): View
    {
        // mount() asked only on the first load: an update replays the page's snapshot.
        abort_unless(Auth::user()?->isAdmin() || Gate::allows('read_customers'), 403);

        return view('livewire.shopper.pages.customer-show')
            ->title(__('shopper::forms.actions.show_label', ['label' => $this->account()->full_name]));
    }

    private function suspensionAction(string $name): Action
    {
        return Action::make($name)
            ->authorize('edit_customers')
            ->visible(fn (): bool => $this->isCustomerOnly())
            ->requiresConfirmation();
    }

    /** What the confirmed dialog said, also when a colleague did it meanwhile. */
    private function setSuspended(bool $suspended, string $done): void
    {
        $this->authorize('edit_customers');
        abort_unless($this->isCustomerOnly(), 403);

        $customer = $this->account();
        if ($customer->isSuspended() !== $suspended) {
            $suspended ? $customer->suspend() : $customer->unsuspend();
        }

        Notification::make()->title($done)->success()->send();
    }

    /** Neither an anonymized account, which belongs to no one, nor staff. */
    private function isCustomerOnly(): bool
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
