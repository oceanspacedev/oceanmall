<?php

declare(strict_types=1);

namespace App\Livewire\Shopper;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Models\OrderShipment;
use App\Shipping\ShipmentMetadata;
use App\Support\FinanceReportService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use Shopper\Core\Enum\OrderRefundStatus;
use Shopper\Core\Models\Contracts\TaxZone;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\OrderRefund;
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
        $this->order->loadMissing(['shippingOption.carrier', 'paymentMethod', 'items', 'zone.countries']);

        $shippingOption = $this->order->shippingOption;
        $carrier = $shippingOption?->carrier;
        $paymentMethod = $this->order->paymentMethod;
        $discountAmount = (int) $this->order->items->sum(static fn ($item): int => (int) ($item->discount_amount ?? 0));
        $itemsNet = (float) $this->order->total();
        $grossItemsSubtotal = $this->order->items->isNotEmpty()
            ? (float) $this->order->items->sum(static fn ($item): int => (int) $item->unit_price_amount * (int) $item->quantity)
            : $itemsNet;
        $itemsQty = (int) $this->order->items->sum('quantity');

        $shipments = OrderShipment::query()
            ->where('order_id', $this->order->id)
            ->get(['id', 'status', 'cost', 'metadata']);
        $activeShipments = $shipments->reject(
            static fn (OrderShipment $shipment): bool => strtolower(trim((string) $shipment->status)) === NormalizeShipmentStatus::CANCELLED
                || ShipmentMetadata::isSupersededByReship($shipment, $shipments),
        );
        $activeCost = (float) $activeShipments->sum(
            static fn (OrderShipment $shipment): int => ShipmentMetadata::effectiveCost($shipment, $shipments),
        );
        $shipmentsCost = ($activeShipments->isNotEmpty() && $activeCost > 0)
            ? $activeCost
            : (float) $shipments
                ->reject(static fn (OrderShipment $shipment): bool => ShipmentMetadata::isSupersededByReship($shipment, $shipments))
                ->sum('cost');
        $shippingPrice = $shippingOption?->price
            ?? ($shipmentsCost > 0 ? $shipmentsCost : max(0, (float) ($this->order->price_amount - $itemsNet)));

        $taxAmount = $this->order->tax_amount ?? 0;
        $isTaxInclusive = $this->resolveTaxInclusivity();
        $total = $this->order->price_amount !== null
            ? (int) $this->order->price_amount
            : (int) ($itemsNet + $shippingPrice + ($isTaxInclusive ? 0 : $taxAmount));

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
        $refundedTotal = (int) OrderRefund::query()
            ->where('order_id', $this->order->id)
            ->where('status', '!=', OrderRefundStatus::Rejected->value)
            ->where('status', '!=', OrderRefundStatus::Cancelled->value)
            ->sum('amount');
        $gatewayFee = (int) ($this->order->gateway_fee ?? 0);
        $netSettlement = $this->order->net_settlement !== null
            ? (int) $this->order->net_settlement
            : max(0, $total - $gatewayFee);
        $cogsTotal = FinanceReportService::costOfGoods($this->order);
        $itemRevenue = FinanceReportService::itemRevenue($total, (int) $shippingPrice, (int) $taxAmount, $refundedTotal);
        $grossProfit = $itemRevenue - $cogsTotal;

        return view('livewire.shopper.order-summary', [
            'subtotal' => $grossItemsSubtotal,
            'shippingPrice' => $shippingPrice,
            'shippingOption' => $shippingOption,
            'taxAmount' => $taxAmount,
            'isTaxInclusive' => $isTaxInclusive,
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
            'grossProfit' => $grossProfit,
            'canViewFinance' => Gate::allows('finance-dashboard'),
        ]);
    }

    protected function resolveTaxInclusivity(): bool
    {
        $zone = $this->order->zone;

        if (! $zone) {
            return false;
        }

        $country = $zone->countries()->first();

        if (! $country) {
            return false;
        }

        $taxZone = resolve(TaxZone::class)::query()
            ->where('country_id', $country->id)
            ->first();

        if (! $taxZone) {
            return false;
        }

        return (bool) $taxZone->is_tax_inclusive;
    }
}
