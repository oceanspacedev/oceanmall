<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('shopper::components.layouts.app')]
class Dashboard extends Component
{
    public function render(): View
    {
        $user = auth()->user();
        $canBrowseOrders = $user !== null
            && ($user->isAdmin() || Gate::allows('browse_orders') || Gate::allows('read_orders'));

        return view('livewire.shopper.pages.dashboard', [
            'canViewFinance' => Gate::allows('finance-dashboard'),
            'canBrowseOrders' => $canBrowseOrders,
        ])->title(__('shopper::pages/dashboard.menu'));
    }
}
