<?php

declare(strict_types=1);

namespace App\Livewire\Shopper;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Models\OrderShipment;
use App\Shipping\ShipmentMetadata;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Shopper\Core\Enum\OrderRefundStatus;
use Shopper\Core\Models\Contracts\TaxZone;
use Shopper\Core\Models\OrderRefund;
use Shopper\Livewire\Components\Orders\OrderSummary as BaseOrderSummary;

class OrderSummary extends BaseOrderSummary
{
    public function render(): View
    {
        $this->order->loadMissing(['shippingOption.carrier', 'paymentMethod', 'items', 'zone.countries']);

        $shippingOption = $this->order->shippingOption;
        $carrier = $shippingOption?->carrier;
        $paymentMethod = $this->order->paymentMethod;
        $subtotal = (float) $this->order->total();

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
            ?? ($shipmentsCost > 0 ? $shipmentsCost : max(0, (float) ($this->order->price_amount - $subtotal)));

        $taxAmount = $this->order->tax_amount ?? 0;
        $isTaxInclusive = $this->resolveTaxInclusivity();
        $total = $this->order->price_amount !== null
            ? (int) $this->order->price_amount
            : (int) ($subtotal + $shippingPrice + ($isTaxInclusive ? 0 : $taxAmount));

        $discountAmount = (int) $this->order->items->sum(static fn ($item): int => (int) ($item->discount_amount ?? 0));
        $refundedTotal = (int) OrderRefund::query()
            ->where('order_id', $this->order->id)
            ->where('status', '!=', OrderRefundStatus::Rejected->value)
            ->where('status', '!=', OrderRefundStatus::Cancelled->value)
            ->sum('amount');
        $gatewayFee = (int) ($this->order->gateway_fee ?? 0);
        $netSettlement = $this->order->net_settlement !== null
            ? (int) $this->order->net_settlement
            : max(0, $total - $gatewayFee);
        $cogsTotal = (int) $this->order->items->sum(static fn ($item): int => (int) ($item->unit_cost_amount ?? 0) * (int) $item->quantity);
        $grossProfit = max(0, $total - $refundedTotal) - $cogsTotal - $gatewayFee;

        return view('livewire.shopper.order-summary', [
            'subtotal' => $subtotal,
            'shippingPrice' => $shippingPrice,
            'shippingOption' => $shippingOption,
            'taxAmount' => $taxAmount,
            'isTaxInclusive' => $isTaxInclusive,
            'carrierLogoUrl' => $carrier?->logo(),
            'paymentLogoUrl' => $paymentMethod?->logo(),
            'itemsCount' => $this->order->items->count(),
            'total' => $total,
            'discountAmount' => $discountAmount,
            'refundedTotal' => $refundedTotal,
            'gatewayFee' => $gatewayFee,
            'netSettlement' => $netSettlement,
            'cogsTotal' => $cogsTotal,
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
