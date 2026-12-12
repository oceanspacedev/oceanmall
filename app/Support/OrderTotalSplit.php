<?php

declare(strict_types=1);

namespace App\Support;

use Shopper\Core\Models\Order;

/**
 * What an order's total paid for: goods, freight and PPN, read from what the
 * order stored at checkout (total, item lines, tax amount, tax lines, parcel
 * costs), never from today's courier rates or tax settings.
 *
 * Checkout stores price_amount = items - discounts + freight, plus the PPN
 * when it was added on top (Shopper's Calculate pipeline). Each item's tax
 * line was computed with one of two formulas (SystemTaxProvider), so it
 * proves whether the PPN sat inside the prices or was added. Without such
 * lines, the parcels' recorded freight proves it when the total minus goods
 * minus that freight leaves exactly the PPN or nothing. When neither proves
 * the mode, the PPN is taken as inside the prices, the lowest profit, and
 * $taxInclusive stays null so the caller can say so.
 */
final readonly class OrderTotalSplit
{
    /**
     * @param  bool|null  $taxInclusive  null when the order holds PPN its records do not place
     */
    private function __construct(
        public int $shipping,
        public int $ppn,
        public ?bool $taxInclusive,
        public int $itemRevenue,
    ) {}

    /**
     * Loads items.taxLines when missing.
     *
     * @param  int  $refunds  money returned to the buyer
     * @param  int|null  $parcelFreight  ShipmentMetadata::freight() of the order's parcels
     */
    public static function of(Order $order, int $refunds, ?int $parcelFreight): self
    {
        $order->loadMissing('items.taxLines');

        $itemsNet = (int) $order->items->sum(static fn ($item): int => (int) $item->unit_price_amount * (int) $item->quantity - (int) ($item->discount_amount ?? 0));
        $ppn = (int) ($order->tax_amount ?? 0);
        $total = (int) $order->price_amount;
        $taxInclusive = $ppn === 0 ? false : (self::taxLinesMode($order) ?? self::parcelMode($total - $itemsNet, $ppn, $parcelFreight));
        $shipping = max(0, $total - $itemsNet - ($taxInclusive === false ? $ppn : 0));

        // The goods earned what the total paid after freight and PPN, never
        // more than the buyer paid.
        return new self(
            shipping: $shipping,
            ppn: $ppn,
            taxInclusive: $taxInclusive,
            itemRevenue: max(0, $total - $shipping - $ppn - $refunds),
        );
    }

    /**
     * Same rule as scripts/qa/reconcile.php: a line proves a mode when its
     * amount matches exactly one formula; the order's lines must agree.
     */
    private static function taxLinesMode(Order $order): ?bool
    {
        $modes = [];

        foreach ($order->items as $item) {
            $gross = (int) $item->unit_price_amount * (int) $item->quantity;

            foreach ($item->taxLines as $line) {
                $rate = (float) $line->rate / 100;
                $added = (int) round($gross * $rate);
                $inside = (int) round($gross - $gross / (1 + $rate));
                $amount = (int) $line->amount;

                if ($amount > 0 && $added !== $inside && in_array($amount, [$added, $inside], true)) {
                    $modes[$amount === $inside ? 'inclusive' : 'exclusive'] = true;
                }
            }
        }

        return count($modes) === 1 ? isset($modes['inclusive']) : null;
    }

    /**
     * @param  int  $beyondGoods  the total minus the goods: freight, plus the PPN when added on top
     */
    private static function parcelMode(int $beyondGoods, int $ppn, ?int $parcelFreight): ?bool
    {
        if ($parcelFreight === null) {
            return null;
        }

        return match ($beyondGoods - $parcelFreight) {
            $ppn => false,
            0 => true,
            default => null,
        };
    }
}
