<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\AllocationOverrideLog;
use Shopper\Core\Models\Order;

/**
 * What an order's total paid for: goods, freight and PPN, read from what the
 * order stored at checkout (total, item lines, tax amount, parcel costs),
 * never from today's courier rates or tax settings.
 *
 * Checkout stores price_amount = items - discounts + freight, plus the PPN
 * when it was added on top (Shopper's Calculate pipeline), and records the
 * freight it charged and the PPN mode (CHECKOUT_TOTALS). A staff move before
 * any charge moves the total with the freight and logs by how much
 * (price_delta in allocation_override_logs). Older orders record neither,
 * and Shopper wrote their tax lines and tax amount from the country's tax
 * zone while checkout may have taxed by the province's. The parcels'
 * recorded freight proves their split only when it leaves the stored PPN on
 * top of it; it proves nothing about PPN inside the prices. Any other split
 * is an estimate: the stored PPN is taken as inside the prices, the lower of
 * its two readings, and $taxInclusive stays null so the caller can say so.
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
     * What the order's total paid for. Loads items when missing.
     *
     * @param  int|null  $parcelFreight  ShipmentMetadata::freight() of the order's parcels
     */
    public static function of(Order $order, ?int $parcelFreight): self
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
            itemRevenue: $total - $shipping - $ppn,
        );
    }

    /**
     * What the buyer kept once $refunds came back. Money sent back comes out
     * of the goods first, the goods and their PPN in proportion, and only
     * what exceeds the goods comes out of the freight.
     */
    public function lessRefunds(int $refunds): self
    {
        $goods = $this->ppn + $this->itemRevenue;
        $keptGoods = max(0, $goods - $refunds);
        $ppn = $goods > 0 ? (int) round($this->ppn * $keptGoods / $goods) : 0;

        return new self(
            shipping: max(0, $this->shipping - max(0, $refunds - $goods)),
            ppn: $ppn,
            taxInclusive: $this->taxInclusive,
            itemRevenue: $keptGoods - $ppn,
        );
    }

    /**
     * Whether the PPN sat inside the prices, as checkout recorded it from the
     * tax zone; null for an order placed before checkout recorded it.
     */
    public static function recordedTaxInclusive(Order $order): ?bool
    {
        return self::checkoutTotals($order)['tax_inclusive'] ?? null;
    }

    /**
     * Whether the PPN sat inside the prices, as checkout recorded it when
     * the freight the total charges leaves the stored PPN on top (added) or
     * nothing (inside): checkout's freight, plus what staff moves before any
     * charge added to it (read only when checkout's freight alone does not
     * explain the total). An older order proves only PPN added on top of its
     * parcels' recorded freight.
     *
     * @param  int  $beyondGoods  the total minus the goods: freight, plus the PPN when added on top
     */
    private static function ppnMode(Order $order, int $beyondGoods, int $ppn, ?int $parcelFreight): ?bool
    {
        $checkout = self::checkoutTotals($order);

        if ($checkout === []) {
            return $parcelFreight !== null && $ppn > 0 && $beyondGoods - $parcelFreight === $ppn ? false : null;
        }

        $inside = $checkout['tax_inclusive'];
        $freight = $beyondGoods - ($inside ? 0 : $ppn);

        return $freight === $checkout['shipping'] || $freight === $checkout['shipping'] + self::repricedFreight($order) ? $inside : null;
    }

    /** What staff moves before any charge added to the order's freight (OverrideAllocation). */
    private static function repricedFreight(Order $order): int
    {
        return (int) AllocationOverrideLog::query()
            ->where('order_id', $order->getKey())
            ->get(['payload'])
            ->sum(static fn (AllocationOverrideLog $log): int => (int) data_get($log->payload, 'price_delta', 0));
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
