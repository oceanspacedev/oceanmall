<?php

declare(strict_types=1);

/*
 | Lane L1, simulated time: moves an order's stored Komerce payment expiry into the past,
 | so `orders:expire-unpaid` treats it as expired without waiting 24 hours. Only the
 | local copy changes; the sandbox payment keeps its own expiry.
 |
 |   php docs/production-readiness/lanes/l1/tools/shift-expiry.php ORD-... [minutes-ago=5]
 */

use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 5);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$number = (string) ($argv[1] ?? '');
$past = now('Asia/Jakarta')->subMinutes((int) ($argv[2] ?? 5))->toIso8601String();
$order = DB::table('sh_orders')->where('number', $number)->first();

if ($order === null) {
    fwrite(STDERR, "order {$number} not found\n");
    exit(1);
}

$metadata = json_decode((string) $order->metadata, true) ?: [];
$before = data_get($metadata, 'komerce.expiry_date');
data_set($metadata, 'komerce.expiry_date', $past);

if (data_get($metadata, 'komerce.payment_instructions') !== null) {
    data_set($metadata, 'komerce.payment_instructions.expiry_date', $past);
}

DB::table('sh_orders')->where('id', $order->id)->update(['metadata' => json_encode($metadata)]);

// The payment action the order page shows is read from the transaction's data.
foreach (DB::table('sh_payment_transactions')->where('order_id', $order->id)->get(['id', 'metadata', 'data']) as $transaction) {
    $changes = [];

    foreach (['metadata', 'data'] as $column) {
        $values = json_decode((string) $transaction->{$column}, true) ?: [];

        if (array_key_exists('expiry_date', $values)) {
            $values['expiry_date'] = $past;
            $changes[$column] = json_encode($values);
        }
    }

    if ($changes !== []) {
        DB::table('sh_payment_transactions')->where('id', $transaction->id)->update($changes);
    }
}

echo "{$number}: stored payment expiry {$before} -> {$past} (simulated time)\n";
