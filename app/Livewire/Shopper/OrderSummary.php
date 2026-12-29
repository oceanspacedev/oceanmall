<?php

declare(strict_types=1);

namespace App\Livewire\Shopper;

use App\Models\OrderShipment;
use App\Shipping\ShipmentMetadata;
use App\Support\FinanceReportService;
use App\Support\OrderRefunds;
use App\Support\OrderTotalSplit;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use Shopper\Core\Models\Discount;
use Shopper\Livewire\Components\Orders\OrderSummary as BaseOrderSummary;

class OrderSummary extends BaseOrderSummary
{
    #[On('order.updated')]
    public function refreshOrder(): void
    {
        $this->order->refresh();
    }

    public function render(): View
    {
        // The order page asked only on its first load: an update replays this panel's snapshot.
        abort_unless(Auth::user()?->isAdmin() || Gate::allows('read_orders'), 403);

        $this->order->loadMissing(['shippingOption.carrier', 'paymentMethod', 'items']);

        $shippingOption = $this->order->shippingOption;
        $carrier = $shippingOption?->carrier;
        $paymentMethod = $this->order->paymentMethod;
        $discountAmount = (int) $this->order->items->sum(static fn ($item): int => (int) ($item->discount_amount ?? 0));
        $itemsNet = (float) $this->order->total();
        $grossItemsSubtotal = $this->order->items->isNotEmpty()
            ? (float) $this->order->items->sum(static fn ($item): int => (int) $item->unit_price_amount * (int) $item->quantity)
            : $itemsNet;
        $itemsQty = (int) $this->order->items->sum('quantity');
        $total = (int) ($this->order->price_amount ?? $itemsNet);
        $refundedTotal = OrderRefunds::of($this->order);
        $parcelFreight = ShipmentMetadata::freight(
            OrderShipment::query()->where('order_id', $this->order->id)->get(['id', 'status', 'cost', 'metadata']),
        );
        $split = OrderTotalSplit::of($this->order, $parcelFreight);

        $discountId = $this->order->discount_id;
        if ($discountId === null) {
            $orderMeta = is_string($this->order->metadata)
                ? json_decode($this->order->metadata, true)
                : (is_array($this->order->metadata) ? $this->order->metadata : []);
            $discountId = is_array($orderMeta) ? ($orderMeta['released_discount_id'] ?? null) : null;
        }
        $discountCode = is_numeric($discountId)
            ? Discount::query()->whereKey((int) $discountId)->value('code')
            : null;
        $gatewayFee = (int) ($this->order->gateway_fee ?? 0);
        $netSettlement = $this->order->net_settlement !== null
            ? (int) $this->order->net_settlement
            : max(0, $total - $gatewayFee);
        $itemRevenue = $split->lessRefunds($refundedTotal)->itemRevenue;
        $cogsTotal = FinanceReportService::costOfGoods($this->order);

        // Nothing was sold: the total was never paid and never will be.
        if (FinanceReportService::cancelledUnpaid($this->order)) {
            $netSettlement = 0;
            $itemRevenue = 0;
        }

        return view('livewire.shopper.order-summary', [
            'subtotal' => $grossItemsSubtotal,
            // The freight line the buyer sees on web and API; the profit uses
            // the freight the order's total holds, shown apart when they differ.
            'shippingPrice' => $parcelFreight ?? $split->shipping,
            'chargedShipping' => $split->shipping,
            'shippingOption' => $shippingOption,
            'taxAmount' => $split->ppn,
            'isTaxInclusive' => $split->taxInclusive === true,
            'ppnProven' => $split->taxInclusive !== null,
            'carrierLogoUrl' => $carrier?->logo(),
            'paymentLogoUrl' => $paymentMethod?->logo(),
            'itemsCount' => max($itemsQty, $this->order->items->count()),
            'total' => $total,
            'discountAmount' => $discountAmount,
            'discountCode' => $discountCode,
            'refundedTotal' => $refundedTotal,
            'gatewayFee' => $gatewayFee,
            'netSettlement' => $netSettlement,
            'cogsTotal' => $cogsTotal,
            'itemRevenue' => $itemRevenue,
            'grossProfit' => $itemRevenue - $cogsTotal,
            'canViewFinance' => Gate::allows('finance-dashboard'),
        ]);
    }
}
