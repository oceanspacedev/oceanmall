<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Dashboard;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;
use Shopper\Core\Models\Order;

final class RecentOrders extends Component
{
    public function render(): View
    {
        $user = auth()->user();

        abort_unless(
            $user !== null && ($user->isAdmin() || Gate::allows('browse_orders') || Gate::allows('read_orders')),
            403,
        );

        $orders = Order::query()
            ->with('customer')
            ->latest('id')
            ->limit(8)
            ->get();

        return view('livewire.shopper.dashboard.recent-orders', [
            'orders' => $orders,
        ]);
    }
}
