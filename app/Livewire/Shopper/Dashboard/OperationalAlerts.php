<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Dashboard;

use App\Models\OrderPaymentProof;
use App\Models\OrderReturnRequest;
use App\Models\PaymentDispute;
use App\Shipping\WarehousePinPoints;
use App\Support\OrderPaymentType;
use App\Support\OrderRefunds;
use App\Support\ProviderQuotaRegistry;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;

final class OperationalAlerts extends Component
{
    public function render(ProviderQuotaRegistry $quotas, WarehousePinPoints $pinPoints): View
    {
        $pendingProofs = OrderPaymentProof::query()->where('status', 'pending')->count();
        $openDisputes = PaymentDispute::query()->where('status', 'open')->count();
        $pendingReturns = OrderReturnRequest::query()->where('status', 'requested')->count();
        $overdueShipments = Order::query()
            ->whereIn('payment_status', [PaymentStatus::Paid->value, PaymentStatus::PartiallyRefunded->value])
            ->whereNotIn('status', [OrderStatus::Cancelled->value, OrderStatus::Archived->value])
            ->where('shipping_status', ShippingStatus::Unfulfilled->value)
            ->where(static function ($q): void {
                $cutoff = now()->subDay();
                $q->where('paid_at', '<', $cutoff)
                    ->orWhere(static fn ($f) => $f->whereNull('paid_at')->where('created_at', '<', $cutoff));
            })
            ->count();

        // Goods are back, the money is not: until the return's refund is recorded.
        $returnsToRefund = OrderReturnRequest::query()
            ->where('status', OrderReturnRequest::STATUS_RESTOCKED)
            ->whereRelation('order', 'payment_status', '!=', PaymentStatus::Refunded->value)
            ->count();

        return view('livewire.shopper.dashboard.operational-alerts', [
            'pendingProofs' => $pendingProofs,
            'openDisputes' => $openDisputes,
            'pendingReturns' => $pendingReturns,
            'overdueShipments' => $overdueShipments,
            'ordersToRefund' => OrderRefunds::owing(),
            'returnsToRefund' => $returnsToRefund,
            // The buyer reads the account number from the method's instructions.
            // Checkout sells a method only in a zone it is attached to.
            'transfersWithoutAccount' => PaymentMethod::query()
                ->where('is_enabled', true)
                ->where(static fn ($query) => $query->whereNull('driver')->orWhereIn('driver', ['', 'manual']))
                ->whereRelation('zones', 'is_enabled', true)
                ->get()
                ->filter(static fn (PaymentMethod $method): bool => blank($method->instructions) && OrderPaymentType::methodIsBankTransfer($method))
                ->pluck('title'),
            'providerQuotas' => $quotas->all(),
            // Checkout offers no courier for a cart shipped from one of these.
            'warehousesWithoutPin' => $pinPoints->missing(),
        ]);
    }
}
