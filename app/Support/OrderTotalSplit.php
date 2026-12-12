<?php

declare(strict_types=1);

namespace App\Support;

use Shopper\Core\Models\Order;

/**
 * What an order's total paid for: goods, freight and PPN, read from what the
 * order stored at checkout (total, item lines, tax amount, parcel costs),
 * never from today's courier rates or tax settings.
 *
 * Checkout stores price_amount = items - discounts + freight, plus the PPN
 * when it was added on top (Shopper's Calculate pipeline), and records the
 * freight it charged and the PPN mode (CHECKOUT_TOTALS). Older orders do not,
 * and Shopper wrote their tax lines and tax amount from the country's tax
 * zone while checkout may have taxed by the province's: only the parcels'
 * recorded freight proves their split, by leaving the stored PPN on top of
 * it or nothing, or a total that holds nothing beyond the goods. Any other
 * split is an estimate: the PPN is taken as inside the prices, the lowest
 * profit, and $taxInclusive stays null so the caller can say so.
 */
final readonly class OrderTotalSplit
{
    /** Order metadata key: {shipping: int, tax_inclusive: bool} as checkout charged them. */
    public const string CHECKOUT_TOTALS = 'checkout_totals';

    /**
     * @param  bool|null  $taxInclusive  null when the split is an estimate
     */
    private function __construct(
        public int $shipping,
        public int $ppn,
        public ?bool $taxInclusive,
        public int $itemRevenue,
    ) {}

    /**
     * Loads items when missing.
     *
     * @param  int  $refunds  money returned to the buyer
     * @param  int|null  $parcelFreight  ShipmentMetadata::freight() of the order's parcels
     */
    public static function of(Order $order, int $refunds, ?int $parcelFreight): self
    {
        $order->loadMissing('items');

        $itemsNet = (int) $order->items->sum(static fn ($item): int => (int) $item->unit_price_amount * (int) $item->quantity - (int) ($item->discount_amount ?? 0));
        $ppn = (int) ($order->tax_amount ?? 0);
        $total = (int) $order->price_amount;
        $taxInclusive = self::ppnMode($order, $total - $itemsNet, $ppn, $parcelFreight);
        $shipping = max(0, $total - $itemsNet - ($taxInclusive === false ? $ppn : 0));

        return new self(
            shipping: $shipping,
            ppn: $ppn,
            taxInclusive: $taxInclusive,
            itemRevenue: max(0, $total - $shipping - $ppn - $refunds),
        );
    }

    /**
     * Whether the PPN sat inside the prices, when the freight checkout
     * charged, or else the one the parcels recorded, leaves the stored PPN
     * on top of it (added) or nothing (inside). A total with nothing beyond
     * the goods held no freight.
     *
     * @param  int  $beyondGoods  the total minus the goods: freight, plus the PPN when added on top
     */
    private static function ppnMode(Order $order, int $beyondGoods, int $ppn, ?int $parcelFreight): ?bool
    {
        $checkout = self::checkoutTotals($order);
        $freight = $checkout['shipping'] ?? $parcelFreight ?? ($beyondGoods === 0 ? 0 : null);

        if ($freight === null) {
            return null;
        }

        $onTop = $beyondGoods - $freight;
        $inside = $checkout['tax_inclusive'] ?? ($onTop === 0 && $ppn > 0);

        return $onTop === ($inside ? 0 : $ppn) ? $inside : null;
    }

    /**
     * @return array{shipping?: int, tax_inclusive?: bool}
     */
    private static function checkoutTotals(Order $order): array
    {
        $metadata = is_string($order->metadata) ? json_decode($order->metadata, true) : $order->metadata;
        $totals = is_array($metadata) ? ($metadata[self::CHECKOUT_TOTALS] ?? null) : null;

        return is_array($totals) && is_int($totals['shipping'] ?? null) && is_bool($totals['tax_inclusive'] ?? null)
            ? ['shipping' => $totals['shipping'], 'tax_inclusive' => $totals['tax_inclusive']]
            : [];
    }
}
