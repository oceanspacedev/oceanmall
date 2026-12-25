<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\OrderShipment;
use App\Shipping\ShipmentMetadata;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Shopper\Core\Enum\OrderRefundStatus;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderRefund;

/**
 * Shared portable finance, COGS, PPN 11%, promo ROI, and settlement calculator
 * backing both `/cpanel/reports/finance` and CSV/XLSX exports.
 */
final class FinanceReportService
{
    /** Payment states of an order whose money came in, a later refund included. */
    private const array PAID = [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded];

    /**
     * @return array{
     *   summary: array{orders: int, gross: int, discount: int, shipping: int, ppn: int, cogs: int, refunds: int, gateway_fee: int, net_revenue: int, item_revenue: int, gross_profit: int, margin_pct: float, unproven_orders: int},
     *   rows: list<array<string, mixed>>
     * }
     */
    public function profitAndMargin(CarbonInterface $from, CarbonInterface $to): array
    {
        $orders = $this->paidOrdersInRange($from, $to);
        $refundsByOrder = self::refundsByOrder($orders->pluck('id')->all());
        $freightByOrder = self::parcelFreightByOrder($orders->pluck('id')->all());
        $unitsOut = self::unitsOutOfCancelled($orders);

        $summary = [
            'orders' => 0,
            'gross' => 0,
            'discount' => 0,
            'shipping' => 0,
            'ppn' => 0,
            'cogs' => 0,
            'refunds' => 0,
            'gateway_fee' => 0,
            'net_revenue' => 0,
            'item_revenue' => 0,
            'gross_profit' => 0,
            'margin_pct' => 0.0,
            'unproven_orders' => 0,
        ];

        $rows = [];

        foreach ($orders as $order) {
            $gross = (int) $order->price_amount;
            $discount = (int) $order->items->sum(static fn ($item): int => (int) ($item->discount_amount ?? 0));
            $cogs = self::costOfGoods($order, $unitsOut[$order->id] ?? []);
            $refunds = (int) ($refundsByOrder[$order->id] ?? 0);
            $split = OrderTotalSplit::of($order, $refunds, $freightByOrder[$order->id] ?? null);
            $shipping = $split->shipping;
            $ppn = $split->ppn;
            $gatewayFee = (int) ($order->gateway_fee ?? 0);
            $netRevenue = max(0, $gross - $refunds);
            $itemRevenue = $split->itemRevenue;
            $grossProfit = $itemRevenue - $cogs;
            $marginPct = $itemRevenue > 0 ? round(($grossProfit / $itemRevenue) * 100, 1) : 0.0;

            $summary['orders']++;
            $summary['gross'] += $gross;
            $summary['discount'] += $discount;
            $summary['shipping'] += $shipping;
            $summary['ppn'] += $ppn;
            $summary['cogs'] += $cogs;
            $summary['refunds'] += $refunds;
            $summary['gateway_fee'] += $gatewayFee;
            $summary['net_revenue'] += $netRevenue;
            $summary['item_revenue'] += $itemRevenue;
            $summary['gross_profit'] += $grossProfit;
            $summary['unproven_orders'] += $split->taxInclusive === null ? 1 : 0;

            $rows[] = [
                'order_id' => (int) $order->id,
                'invoice_number' => (string) ($order->invoice_number ?: '-'),
                'order_number' => (string) $order->number,
                'paid_at' => ($order->paid_at ?? $order->created_at) !== null
                    ? Carbon::parse($order->paid_at ?? $order->created_at)->timezone('Asia/Jakarta')->format('Y-m-d H:i')
                    : '',
                'customer' => (string) ($order->customer?->full_name ?: $order->shippingAddress?->full_name ?: 'Tamu'),
                'gross' => $gross,
                'discount' => $discount,
                'shipping' => $shipping,
                'ppn' => $ppn,
                'cogs' => $cogs,
                'refunds' => $refunds,
                'gateway_fee' => $gatewayFee,
                'net_revenue' => $netRevenue,
                'item_revenue' => $itemRevenue,
                'gross_profit' => $grossProfit,
                'margin_pct' => $marginPct,
                'ppn_proven' => $split->taxInclusive !== null,
            ];
        }

        $summary['margin_pct'] = $summary['item_revenue'] > 0
            ? round(($summary['gross_profit'] / $summary['item_revenue']) * 100, 1)
            : 0.0;

        return ['summary' => $summary, 'rows' => $rows];
    }

    /**
     * @return array{summary: array{orders: int, taxable_total: int, dpp: int, ppn: int}, rows: list<array<string, mixed>>}
     */
    public function ppnReport(CarbonInterface $from, CarbonInterface $to): array
    {
        $orders = $this->paidOrdersInRange($from, $to);
        $refundsByOrder = self::refundsByOrder($orders->pluck('id')->all());

        $summary = ['orders' => 0, 'taxable_total' => 0, 'dpp' => 0, 'ppn' => 0];
        $rows = [];

        foreach ($orders as $order) {
            $refunds = (int) ($refundsByOrder[$order->id] ?? 0);
            $taxable = max(0, (int) $order->price_amount - $refunds);
            $dpp = (int) round($taxable / 1.11);
            $ppn = max(0, $taxable - $dpp);

            $summary['orders']++;
            $summary['taxable_total'] += $taxable;
            $summary['dpp'] += $dpp;
            $summary['ppn'] += $ppn;

            $rows[] = [
                'invoice_number' => (string) ($order->invoice_number ?: '-'),
                'order_number' => (string) $order->number,
                'paid_at' => ($order->paid_at ?? $order->created_at) !== null
                    ? Carbon::parse($order->paid_at ?? $order->created_at)->timezone('Asia/Jakarta')->format('Y-m-d H:i')
                    : '',
                'customer' => (string) ($order->customer?->full_name ?: $order->shippingAddress?->full_name ?: 'Tamu'),
                'dpp' => $dpp,
                'ppn' => $ppn,
                'total' => $taxable,
            ];
        }

        return ['summary' => $summary, 'rows' => $rows];
    }

    /**
     * @return array{summary: array{promos_used: int, orders: int, total_discount: int, attributed_gmv: int, net_margin: int, unproven_orders: int}, rows: list<array<string, mixed>>}
     */
    public function promoRoi(CarbonInterface $from, CarbonInterface $to): array
    {
        $orders = $this->paidOrdersInRange($from, $to, onlyDiscounted: true);
        $refundsByOrder = self::refundsByOrder($orders->pluck('id')->all());
        $freightByOrder = self::parcelFreightByOrder($orders->pluck('id')->all());
        $unitsOut = self::unitsOutOfCancelled($orders);
        $discounts = Discount::query()
            ->whereIn('id', $orders->pluck('discount_id')->filter()->unique()->all())
            ->pluck('code', 'id');

        $grouped = [];
        $summary = ['promos_used' => 0, 'orders' => 0, 'total_discount' => 0, 'attributed_gmv' => 0, 'net_margin' => 0, 'unproven_orders' => 0];

        foreach ($orders as $order) {
            $discountId = (int) $order->discount_id;
            $code = (string) ($discounts[$discountId] ?? ('PROMO-#'.$discountId));
            $refunds = (int) ($refundsByOrder[$order->id] ?? 0);
            $netRevenue = max(0, (int) $order->price_amount - $refunds);
            $discount = (int) $order->items->sum(static fn ($item): int => (int) ($item->discount_amount ?? 0));
            $cogs = self::costOfGoods($order, $unitsOut[$order->id] ?? []);
            $split = OrderTotalSplit::of($order, $refunds, $freightByOrder[$order->id] ?? null);
            $netMargin = $split->itemRevenue - $cogs - (int) ($order->gateway_fee ?? 0);
            $estimated = $split->taxInclusive === null ? 1 : 0;

            if (! isset($grouped[$code])) {
                $grouped[$code] = [
                    'code' => $code,
                    'orders' => 0,
                    'total_discount' => 0,
                    'attributed_gmv' => 0,
                    'net_margin' => 0,
                    'unproven_orders' => 0,
                ];
            }

            $grouped[$code]['orders']++;
            $grouped[$code]['total_discount'] += $discount;
            $grouped[$code]['attributed_gmv'] += $netRevenue;
            $grouped[$code]['net_margin'] += $netMargin;
            $grouped[$code]['unproven_orders'] += $estimated;

            $summary['orders']++;
            $summary['total_discount'] += $discount;
            $summary['attributed_gmv'] += $netRevenue;
            $summary['net_margin'] += $netMargin;
            $summary['unproven_orders'] += $estimated;
        }

        $rows = array_values($grouped);
        $summary['promos_used'] = count($rows);

        return ['summary' => $summary, 'rows' => $rows];
    }

    /**
     * @return array{
     *   summary: array{orders: int, gross: int, gateway_fee: int, net_settlement: int, cod_unremitted: int},
     *   channels: list<array<string, mixed>>,
     *   cod_orders: list<array<string, mixed>>
     * }
     */
    public function settlementAndCod(CarbonInterface $from, CarbonInterface $to): array
    {
        $paidOrders = $this->paidOrdersInRange($from, $to);
        $channels = [];
        $summary = ['orders' => 0, 'gross' => 0, 'gateway_fee' => 0, 'net_settlement' => 0, 'cod_unremitted' => 0];

        foreach ($paidOrders as $order) {
            $driver = $order->paymentMethod?->driver ?: 'manual';
            $title = $order->paymentMethod?->title ?: 'Manual';
            $key = $driver.'|'.$title;
            $gross = (int) $order->price_amount;
            $fee = (int) ($order->gateway_fee ?? 0);
            $net = $order->net_settlement !== null ? (int) $order->net_settlement : max(0, $gross - $fee);

            if (! isset($channels[$key])) {
                $channels[$key] = [
                    'driver' => $driver,
                    'method' => $title,
                    'orders' => 0,
                    'gross' => 0,
                    'gateway_fee' => 0,
                    'net_settlement' => 0,
                ];
            }

            $channels[$key]['orders']++;
            $channels[$key]['gross'] += $gross;
            $channels[$key]['gateway_fee'] += $fee;
            $channels[$key]['net_settlement'] += $net;

            $summary['orders']++;
            $summary['gross'] += $gross;
            $summary['gateway_fee'] += $fee;
            $summary['net_settlement'] += $net;
        }

        $start = $from->copy()->startOfDay();
        $end = $to->copy()->endOfDay();

        $allPeriodOrders = Order::query()
            ->with(['paymentMethod', 'customer'])
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->whereBetween('created_at', [$start, $end])
            ->orderByDesc('id')
            ->get();

        $codOrders = [];
        foreach ($allPeriodOrders as $order) {
            if (! OrderPaymentType::isCod($order)) {
                continue;
            }

            $canRemit = $order->payment_status === PaymentStatus::Pending;
            if ($canRemit) {
                $summary['cod_unremitted'] += (int) $order->price_amount;
            }

            $codOrders[] = [
                'order_id' => (int) $order->id,
                'order_number' => (string) $order->number,
                'customer' => (string) ($order->customer?->full_name ?: 'Tamu'),
                'price_amount' => (int) $order->price_amount,
                'payment_status' => (string) $order->payment_status->value,
                'cod_remitted_at' => $order->cod_remitted_at !== null
                    ? Carbon::parse($order->cod_remitted_at)->timezone('Asia/Jakarta')->format('Y-m-d H:i')
                    : null,
                'can_remit' => $canRemit,
            ];
        }

        return [
            'summary' => $summary,
            'channels' => array_values($channels),
            'cod_orders' => $codOrders,
        ];
    }

    /**
     * Cost of the goods an order sold, from the items' cost snapshot. A
     * cancelled order sold only the units that never came back into stock.
     * Every stock movement of an order (checkout reservation, cancel release,
     * return restock, allocation override) is a Shopper inventory history row
     * that references the order, so their sum per product is that count.
     *
     * @param  array<string, int>|null  $unitsOut  units out of stock per "type:id", loaded when null
     */
    public static function costOfGoods(Order $order, ?array $unitsOut = null): int
    {
        if ($order->status !== OrderStatus::Cancelled) {
            return (int) $order->items->sum(static fn ($item): int => (int) ($item->unit_cost_amount ?? 0) * (int) $item->quantity);
        }

        $unitsOut ??= self::unitsOutOfCancelled(collect([$order]))[$order->id] ?? [];

        // Lines of one product share its units: each unit is booked once, to
        // the lowest line id first (the ledger names the product, not the line).
        $cogs = 0;
        foreach ($order->items->sortBy('id') as $item) {
            $key = $item->product_type.':'.$item->product_id;
            $units = min((int) $item->quantity, max(0, $unitsOut[$key] ?? 0));
            $unitsOut[$key] = ($unitsOut[$key] ?? 0) - $units;
            $cogs += (int) ($item->unit_cost_amount ?? 0) * $units;
        }

        return $cogs;
    }

    /** A cancelled order whose money never came in: the reports leave it out (paidOrdersInRange()). */
    public static function cancelledUnpaid(Order $order): bool
    {
        return $order->status === OrderStatus::Cancelled
            && ! in_array($order->payment_status, self::PAID, true);
    }

    /**
     * Units each cancelled order in $orders still holds out of stock, per
     * product, in one query for the whole report.
     *
     * @param  Collection<int, Order>  $orders
     * @return array<int, array<string, int>>
     */
    private static function unitsOutOfCancelled(Collection $orders): array
    {
        $ids = $orders->filter(static fn (Order $order): bool => $order->status === OrderStatus::Cancelled)->pluck('id')->all();

        if ($ids === []) {
            return [];
        }

        $unitsOut = [];

        InventoryHistory::query()
            ->selectRaw('reference_id, stockable_type, stockable_id, SUM(quantity) as quantity')
            ->where('reference_type', (new Order)->getMorphClass())
            ->whereIn('reference_id', $ids)
            ->groupBy('reference_id', 'stockable_type', 'stockable_id')
            ->toBase()
            ->get()
            ->each(static function (object $row) use (&$unitsOut): void {
                $unitsOut[(int) $row->reference_id][$row->stockable_type.':'.$row->stockable_id] = -(int) $row->quantity;
            });

        return $unitsOut;
    }

    /**
     * @return Collection<int, Order>
     */
    private function paidOrdersInRange(CarbonInterface $from, CarbonInterface $to, bool $onlyDiscounted = false): Collection
    {
        $start = $from->copy()->startOfDay();
        $end = $to->copy()->endOfDay();

        return Order::query()
            ->with(['items', 'customer', 'paymentMethod', 'shippingAddress'])
            ->when($onlyDiscounted, static fn ($q) => $q->whereNotNull('discount_id'))
            ->whereIn('payment_status', self::PAID)
            ->where(static function ($query) use ($start, $end): void {
                $query->whereBetween('paid_at', [$start, $end])
                    ->orWhere(static function ($fallback) use ($start, $end): void {
                        $fallback->whereNull('paid_at')->whereBetween('created_at', [$start, $end]);
                    });
            })
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @param  list<int>  $orderIds
     * @return array<int, int>
     */
    public static function refundsByOrder(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $out = [];
        foreach (array_chunk(array_values(array_unique($orderIds)), 1000) as $chunk) {
            $rows = OrderRefund::query()
                ->whereIn('order_id', $chunk)
                // Money actually returned, the rule RecordOrderRefund uses: a ticket
                // still awaiting processing is not a refund yet.
                ->whereIn('status', [OrderRefundStatus::Refunded->value, OrderRefundStatus::Partial_Refund->value])
                ->selectRaw('order_id, SUM(amount) as total_refund')
                ->groupBy('order_id')
                ->pluck('total_refund', 'order_id');

            foreach ($rows as $oid => $total) {
                $out[(int) $oid] = (int) $total;
            }
        }

        return $out;
    }

    /**
     * @param  list<int>  $orderIds
     * @return array<int, int> ShipmentMetadata::freight() per order that has parcels
     */
    private static function parcelFreightByOrder(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $out = [];
        foreach (array_chunk(array_values(array_unique($orderIds)), 1000) as $chunk) {
            $grouped = OrderShipment::query()
                ->whereIn('order_id', $chunk)
                ->get(['id', 'order_id', 'status', 'cost', 'metadata'])
                ->groupBy('order_id');

            foreach ($grouped as $oid => $shipments) {
                $freight = ShipmentMetadata::freight($shipments);
                if ($freight !== null) {
                    $out[(int) $oid] = $freight;
                }
            }
        }

        return $out;
    }
}
