<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Models\OrderShipment;
use App\Shipping\ShipmentMetadata;
use Illuminate\Support\Collection;
use Shopper\Core\Models\Order;

/**
 * The order total as the buyer sees it on the account page, in the app, in the order e-mails and
 * on the invoice: goods - discount + shipping (+ PPN added on top) = total. Shipping is the freight
 * the total charged whenever OrderTotalSplit proves it: a staff move of a paid order, or of one
 * whose charge was issued, re-costs the parcels and keeps the total; a move before any charge
 * moves the total with the freight. Otherwise (orders placed before checkout recorded its totals)
 * it is what the live parcels cost (a cancelled or reshipped parcel no longer counts), else what
 * the parcels were quoted, else the chosen shipping option, else what the total charged beyond
 * the goods (less the PPN checkout recorded as added on top). Whether the PPN sat inside the
 * prices is what checkout recorded from the tax zone (OrderTotalSplit::recordedTaxInclusive());
 * only orders placed before it was recorded are read from the sums.
 */
final class OrderTotals
{
    /**
     * @param  Collection<int, OrderShipment>  $shipments  every shipment of the order
     * @return array{subtotal: int, discount: int, tax: int, tax_inclusive: bool, shipping: int, total: int}
     */
    public static function of(Order $order, Collection $shipments): array
    {
        $subtotal = (int) $order->items->sum(static fn ($item): int => (int) $item->unit_price_amount * (int) $item->quantity);
        $discount = (int) $order->items->sum(static fn ($item): int => (int) $item->discount_amount);
        $liveShipments = $shipments->reject(
            static fn (OrderShipment $shipment): bool => strtolower(trim((string) $shipment->status)) === NormalizeShipmentStatus::CANCELLED
                || ShipmentMetadata::isSupersededByReship($shipment, $shipments),
        );
        $activeCost = (int) $liveShipments->sum(
            static fn (OrderShipment $shipment): int => ShipmentMetadata::effectiveCost($shipment, $shipments),
        );
        $charged = OrderTotalSplit::of($order, ShipmentMetadata::freight($shipments));
        $total = (int) $order->price_amount;
        $tax = (int) ($order->tax_amount ?? 0);
        $taxInclusive = OrderTotalSplit::recordedTaxInclusive($order);
        $shipping = match (true) {
            $charged->taxInclusive !== null => $charged->shipping,
            $liveShipments->isNotEmpty() && $activeCost > 0 => $activeCost,
            $shipments->isNotEmpty() => (int) $shipments
                ->reject(static fn (OrderShipment $shipment): bool => ShipmentMetadata::isSupersededByReship($shipment, $shipments))
                ->sum('cost'),
            default => (int) ($order->shippingOption?->price ?? max(0, $total - $subtotal + $discount - ($taxInclusive === false ? $tax : 0))),
        };

        return [
            'subtotal' => $subtotal,
            'discount' => $discount,
            'tax' => $tax,
            'tax_inclusive' => $taxInclusive ?? ($subtotal - $discount + $shipping) === $total,
            'shipping' => $shipping,
            'total' => $total,
        ];
    }
}
