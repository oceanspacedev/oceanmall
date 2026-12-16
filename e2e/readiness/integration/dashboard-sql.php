<?php

declare(strict_types=1);

/**
 * The /cpanel/dashboard figures recomputed with raw SQL on the candidate database, for L3-031.
 *
 *   php e2e/readiness/integration/dashboard-sql.php
 *
 * Rules (from app/Support/FinanceReportService.php and app/Livewire/Shopper/Dashboard/*):
 * an order counts in a period when payment_status is paid, partially_refunded or refunded and
 * paid_at (or created_at when paid_at is null) falls between the first day's 00:00 and today's
 * 23:59:59 (Asia/Jakarta). Net revenue is max(0, price_amount - refunds with status refunded or
 * partial_refund). Gross profit is net revenue - cost of goods - gateway_fee; a cancelled
 * order's cost of goods counts only the units its stock ledger still holds out, lowest line id
 * first. Only DB::select with SQL text is used here, no application service.
 */

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! app()->isLocal() || DB::connection()->getDatabaseName() !== 'oceanmall_candidate') {
    throw new RuntimeException('Run against the local integration candidate database only.');
}

$now = CarbonImmutable::now('Asia/Jakarta');

function paidOrders(string $from, string $to): array
{
    return DB::select(<<<'SQL'
        select o.id, o.number, o.status, o.price_amount, coalesce(o.gateway_fee, 0) as gateway_fee,
               to_char(coalesce(o.paid_at, o.created_at), 'YYYY-MM-DD') as paid_day,
               coalesce((select sum(r.amount) from sh_order_refunds r
                         where r.order_id = o.id and r.status in ('refunded', 'partial_refund')), 0) as refunds
        from sh_orders o
        where o.payment_status in ('paid', 'partially_refunded', 'refunded')
          and ((o.paid_at between ? and ?) or (o.paid_at is null and o.created_at between ? and ?))
        order by o.id desc
        SQL, [$from, $to, $from, $to]);
}

function costOfGoods(object $order): int
{
    $items = DB::select('select id, product_type, product_id, quantity, coalesce(unit_cost_amount, 0) as unit_cost from sh_order_items where order_id = ? order by id', [$order->id]);

    if ($order->status !== 'cancelled') {
        return array_sum(array_map(static fn (object $item): int => (int) $item->unit_cost * (int) $item->quantity, $items));
    }

    $out = [];
    foreach (DB::select(<<<'SQL'
        select stockable_type, stockable_id, -sum(quantity) as units_out
        from sh_inventory_histories
        where reference_type = 'order' and reference_id = ?
        group by stockable_type, stockable_id
        SQL, [$order->id]) as $row) {
        $out[$row->stockable_type.':'.$row->stockable_id] = (int) $row->units_out;
    }

    $cogs = 0;
    foreach ($items as $item) {
        $key = $item->product_type.':'.$item->product_id;
        $units = min((int) $item->quantity, max(0, $out[$key] ?? 0));
        $out[$key] = ($out[$key] ?? 0) - $units;
        $cogs += (int) $item->unit_cost * $units;
    }

    return $cogs;
}

function summary(array $orders): array
{
    $net = 0;
    $profit = 0;
    foreach ($orders as $order) {
        $orderNet = max(0, (int) $order->price_amount - (int) $order->refunds);
        $net += $orderNet;
        $profit += $orderNet - costOfGoods($order) - (int) $order->gateway_fee;
    }
    $count = count($orders);

    return [
        'orders' => $count,
        'net_revenue' => $net,
        'gross_profit' => $profit,
        'margin_pct' => $net > 0 ? round($profit / $net * 100, 1) : 0.0,
        'aov' => $count > 0 ? (int) round($net / $count) : 0,
    ];
}

$periods = [
    '7d' => $now->subDays(6),
    '30d' => $now->subDays(29),
    'mtd' => $now->startOfMonth(),
    'ytd' => $now->startOfYear(),
];
$end = $now->endOfDay()->format('Y-m-d H:i:s');
$stats = [];
foreach ($periods as $key => $from) {
    $stats[$key] = summary(paidOrders($from->startOfDay()->format('Y-m-d H:i:s'), $end));
}

$chartOrders = paidOrders($now->subDays(13)->startOfDay()->format('Y-m-d H:i:s'), $end);
$chartDays = [];
for ($i = 13; $i >= 0; $i--) {
    $chartDays[$now->subDays($i)->format('Y-m-d')] = 0;
}
foreach ($chartOrders as $order) {
    if (array_key_exists($order->paid_day, $chartDays)) {
        $chartDays[$order->paid_day] += max(0, (int) $order->price_amount - (int) $order->refunds);
    }
}

$top = DB::select(<<<'SQL'
    select i.name, i.sku, sum(i.quantity) as total_qty, sum(i.unit_price_amount * i.quantity) as total_sales
    from sh_order_items i join sh_orders o on o.id = i.order_id
    where o.deleted_at is null and o.payment_status = 'paid' and o.status <> 'cancelled'
    group by i.name, i.sku
    order by total_sales desc
    limit 6
    SQL);

$cutoff = $now->subDay()->format('Y-m-d H:i:s');
$alerts = [
    'pending_proofs' => DB::selectOne("select count(*) as n from order_payment_proofs where status = 'pending'")->n,
    'open_disputes' => DB::selectOne("select count(*) as n from payment_disputes where status = 'open'")->n,
    'pending_returns' => DB::selectOne("select count(*) as n from order_return_requests where status = 'requested'")->n,
    'overdue_shipments' => DB::selectOne(<<<'SQL'
        select count(*) as n from sh_orders
        where deleted_at is null and payment_status = 'paid' and status <> 'cancelled' and shipping_status = 'unfulfilled'
          and (paid_at < ? or (paid_at is null and created_at < ?))
        SQL, [$cutoff, $cutoff])->n,
];

$recent = DB::select('select number, price_amount from sh_orders where deleted_at is null order by id desc limit 8');

echo json_encode([
    'at' => $now->toIso8601String(),
    'stats' => $stats,
    'chart_total' => array_sum($chartDays),
    'chart_days' => $chartDays,
    'top' => $top,
    'alerts' => array_map('intval', $alerts),
    'recent' => $recent,
], JSON_THROW_ON_ERROR);
