<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Models\OrderShipment;
use App\Shipping\ShipmentMetadata;
use Illuminate\Support\Collection;
use Shopper\Core\Models\Order;

/**
 * The order total as the buyer sees it on the account page, in the app and in the order e-mails.
 * Shipping is what the live parcels cost (a cancelled or reshipped parcel no longer counts), else
 * what the parcels were quoted, else the chosen shipping option. Whether the PPN sat inside the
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
        $shipping = ($liveShipments->isNotEmpty() && $activeCost > 0)
            ? $activeCost
            : ($shipments->isNotEmpty()
                ? (int) $shipments
                    ->reject(static fn (OrderShipment $shipment): bool => ShipmentMetadata::isSupersededByReship($shipment, $shipments))
                    ->sum('cost')
                : (int) ($order->shippingOption?->price ?? 0));
        $total = (int) $order->price_amount;

        return [
            'subtotal' => $subtotal,
            'discount' => $discount,
            'tax' => (int) ($order->tax_amount ?? 0),
            'tax_inclusive' => OrderTotalSplit::recordedTaxInclusive($order) ?? ($subtotal - $discount + $shipping) === $total,
            'shipping' => $shipping,
            'total' => $total,
        ];
    }
}
