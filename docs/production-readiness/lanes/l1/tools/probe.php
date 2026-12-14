<?php

declare(strict_types=1);

/*
 | Lane L1 probe: prints one order as every role and module sees it in the database.
 |
 |   php docs/production-readiness/lanes/l1/tools/probe.php ORD-20261211-000051 [--json]
 |
 | Read-only. Never prints a credential.
 */

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 5);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$number = $argv[1] ?? null;
$asJson = in_array('--json', $argv, true);

if (! is_string($number) || $number === '') {
    fwrite(STDERR, "usage: probe.php ORD-... [--json]\n");
    exit(2);
}

$order = DB::table('sh_orders')->where('number', $number)->first();

if ($order === null) {
    fwrite(STDERR, "order {$number} not found\n");
    exit(1);
}

$decode = static fn (?string $json): mixed => $json === null ? null : json_decode($json, true);

$items = DB::table('sh_order_items')->where('order_id', $order->id)->orderBy('id')->get();
$stockAlias = static function (string $type): string {
    return Relation::getMorphAlias($type);
};

$itemRows = [];
$subtotal = 0;
$discountSum = 0;
$taxSum = 0;

foreach ($items as $item) {
    $alias = $stockAlias((string) $item->product_type);
    $stock = (int) DB::table('sh_inventory_histories')
        ->where('stockable_type', $alias)
        ->where('stockable_id', $item->product_id)
        ->sum('quantity');
    $movements = DB::table('sh_inventory_histories')
        ->where('stockable_type', $alias)
        ->where('stockable_id', $item->product_id)
        ->where('created_at', '>=', $order->created_at)
        ->orderBy('id')
        ->get(['quantity', 'event', 'reference_type', 'reference_id', 'inventory_id', 'created_at'])
        ->map(static fn ($m): array => (array) $m)
        ->all();
    $line = (int) $item->unit_price_amount * (int) $item->quantity;
    $subtotal += $line;
    $discountSum += (int) $item->discount_amount;
    $taxSum += (int) $item->tax_amount;
    $itemRows[] = [
        'name' => $item->name,
        'sku' => $item->sku,
        'stockable' => $alias.'#'.$item->product_id,
        'quantity' => (int) $item->quantity,
        'unit_price' => (int) $item->unit_price_amount,
        'line_total' => $line,
        'discount_amount' => (int) $item->discount_amount,
        'tax_amount' => (int) $item->tax_amount,
        'fulfillment_status' => $item->fulfillment_status,
        'stock_now' => $stock,
        'stock_movements_since_order' => $movements,
    ];
}

$shipments = DB::table('order_shipments')->where('order_id', $order->id)->orderBy('id')->get()
    ->map(static function ($s) use ($decode): array {
        $row = (array) $s;
        $row['metadata'] = $decode($s->metadata);

        return $row;
    })->all();
$shippingCost = array_sum(array_map(static fn (array $s): int => (int) $s['cost'], $shipments));

$transactions = DB::table('sh_payment_transactions')->where('order_id', $order->id)->orderBy('id')->get()
    ->map(static function ($t) use ($decode): array {
        $row = (array) $t;
        $row['data'] = $decode($t->data);
        $row['metadata'] = $decode($t->metadata);

        return $row;
    })->all();

$discount = $order->discount_id
    ? (array) DB::table('sh_discounts')->where('id', $order->discount_id)->first(['id', 'code', 'type', 'value', 'usage_limit', 'total_use'])
    : null;
$released = $decode($order->metadata)['released_discount_id'] ?? null;
$redemptions = DB::table('discount_redemptions')->where('order_id', $order->id)->get(['discount_id', 'released_at', 'created_at'])
    ->map(static fn ($r): array => (array) $r)->all();

$customer = $order->customer_id ? DB::table('users')->where('id', $order->customer_id)->first(['id', 'email']) : null;
$notifications = $customer === null ? [] : DB::table('notifications')
    ->where('notifiable_id', $customer->id)
    ->orderBy('created_at')
    ->get(['type', 'data', 'created_at'])
    ->filter(static fn ($n): bool => str_contains((string) $n->data, $number))
    ->map(static function ($n) use ($decode): array {
        $data = $decode($n->data);

        return ['created_at' => $n->created_at, 'type' => class_basename((string) $n->type), 'title' => $data['title'] ?? null, 'kind' => $data['type'] ?? null];
    })->values()->all();

$mail = [];
$log = storage_path('logs/laravel.log');
if (is_file($log)) {
    $handle = fopen($log, 'r');
    $current = null;
    while (($lineText = fgets($handle)) !== false) {
        if (preg_match('/^\[(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\] \w+\.\w+: (Message-ID|From:)/', $lineText, $m)) {
            $current = ['at' => $m[1], 'subject' => null, 'to' => null, 'mentions' => false];
        }
        if ($current !== null && str_starts_with($lineText, 'Subject: ')) {
            $current['subject'] = trim(substr($lineText, 9));
        }
        if ($current !== null && str_starts_with($lineText, 'To: ')) {
            $current['to'] = trim(substr($lineText, 4));
        }
        if ($current !== null && str_contains($lineText, $number)) {
            $current['mentions'] = true;
        }
        if ($current !== null && $current['subject'] !== null && $current['mentions']) {
            $key = $current['at'].$current['subject'];
            $mail[$key] = ['at' => $current['at'], 'to' => $current['to'], 'subject' => $current['subject']];
        }
    }
    fclose($handle);
}

$refunds = DB::table('sh_order_refunds')->where('order_id', $order->id)->get(['amount', 'status', 'method', 'reference', 'reason', 'driver', 'created_at'])
    ->map(static fn ($r): array => (array) $r)->all();
$shopperShipping = DB::table('sh_order_shipping')->where('order_id', $order->id)->get(['status', 'tracking_number', 'shipped_at', 'received_at', 'carrier_id'])
    ->map(static fn ($r): array => (array) $r)->all();
$notes = DB::table('order_notes')->where('order_id', $order->id)->orderBy('id')->get()->map(static fn ($r): array => (array) $r)->all();

$result = [
    'order' => [
        'id' => $order->id,
        'number' => $order->number,
        'customer' => $customer?->email,
        'status' => $order->status,
        'payment_status' => $order->payment_status,
        'shipping_status' => $order->shipping_status,
        'price_amount' => (int) $order->price_amount,
        'tax_amount' => $order->tax_amount,
        'discount_code' => $order->discount_code,
        'discount_id' => $order->discount_id,
        'discount_value_at_apply' => $order->discount_value_at_apply,
        'payment_method_id' => $order->payment_method_id,
        'invoice_number' => $order->invoice_number,
        'paid_at' => $order->paid_at,
        'cancelled_at' => $order->cancelled_at,
        'gateway_fee' => $order->gateway_fee,
        'net_settlement' => $order->net_settlement,
        'actual_shipping_cost' => $order->actual_shipping_cost,
        'created_at' => $order->created_at,
        'metadata' => $decode($order->metadata),
    ],
    'money_check' => [
        'items_subtotal' => $subtotal,
        'items_discount' => $discountSum,
        'items_tax' => $taxSum,
        'shipments_cost' => $shippingCost,
        'expected_price_amount' => $subtotal - $discountSum + $shippingCost,
        'price_amount' => (int) $order->price_amount,
        'matches' => $subtotal - $discountSum + $shippingCost === (int) $order->price_amount,
        'all_integers' => ! preg_match('/\.\d*[1-9]/', (string) $order->price_amount),
    ],
    'items' => $itemRows,
    'payment_transactions' => $transactions,
    'shipments' => $shipments,
    'shopper_order_shipping' => $shopperShipping,
    'discount' => $discount,
    'released_discount_id' => $released,
    'discount_redemptions' => $redemptions,
    'refunds' => $refunds,
    'notes' => $notes,
    'customer_notifications' => $notifications,
    'mail' => array_values($mail),
];

// Long provider blobs (the label PDF in base64) only say how long they are.
array_walk_recursive($result, static function (mixed &$value): void {
    if (is_string($value) && strlen($value) > 400) {
        $value = '<'.strlen($value).' chars>';
    }
});

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL;
