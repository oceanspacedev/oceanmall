<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use OpenSpout\Reader\XLSX\Reader;
use Shopper\Core\Enum\OrderRefundStatus;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderRefund;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->isLocal() || config('database.connections.pgsql.database') !== 'oceanmall_l2_cod_finance') {
    throw new RuntimeException('This command requires the isolated L2 database.');
}

function verify(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($label.': expected '.json_encode($expected).' but found '.json_encode($actual));
    }
}

$directory = $argv[1];
$ids = array_map('intval', explode(',', $argv[2]));
$orders = Order::query()->with(['items', 'paymentMethod'])->findMany($ids);
verify(count($ids), $orders->count(), 'Selected orders');

foreach (['margin', 'ppn', 'promo', 'settlement'] as $tab) {
    $csv = fopen($directory.'/'.$tab.'.csv', 'rb');
    verify("\xEF\xBB\xBF", fread($csv, 3), $tab.' UTF-8 BOM');
    $fileRows = [];
    while (($row = fgetcsv($csv, escape: '')) !== false) {
        $fileRows[] = $row;
    }
    fclose($csv);

    $reader = new Reader;
    $reader->open($directory.'/'.$tab.'.xlsx');
    $xlsxRows = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $xlsxRows[] = array_map(strval(...), $row->toArray());
        }
    }
    $reader->close();
    verify($fileRows, $xlsxRows, $tab.' CSV equals XLSX');

    $headers = array_shift($fileRows);
    $exports[$tab] = array_map(static fn (array $row): array => array_combine($headers, $row), $fileRows);
    echo $tab.' CSV and XLSX match. Rows: '.count($fileRows).PHP_EOL;
}

$channels = [];
$promos = [];
foreach ($orders as $order) {
    $gross = (int) PaymentTransaction::query()
        ->where('order_id', $order->id)
        ->where('status', TransactionStatus::Success)
        ->where('type', TransactionType::Capture)
        ->sum('amount');
    $refund = (int) PaymentTransaction::query()
        ->where('order_id', $order->id)
        ->where('status', TransactionStatus::Success)
        ->where('type', TransactionType::Refund)
        ->sum('amount');
    $refundLedger = (int) OrderRefund::query()->where('order_id', $order->id)
        ->whereIn('status', [OrderRefundStatus::Refunded->value, OrderRefundStatus::Partial_Refund->value])
        ->sum('amount');
    verify((int) $order->price_amount, $gross, $order->number.' received amount');
    verify($refundLedger, $refund, $order->number.' refunded amount');
    $fee = (int) $order->gateway_fee;
    $net = $gross - $refund;
    $cogs = $order->items->sum(static fn ($item): int => $item->quantity * (int) $item->unit_cost_amount);
    $discount = (int) $order->items->sum('discount_amount');
    $dpp = (int) round($net / 1.11);
    $channelName = $order->paymentMethod->title;
    $channels[$channelName]['orders'] = ($channels[$channelName]['orders'] ?? 0) + 1;
    $channels[$channelName]['gross'] = ($channels[$channelName]['gross'] ?? 0) + $gross;
    $channels[$channelName]['fee'] = ($channels[$channelName]['fee'] ?? 0) + $fee;

    if ($order->discount_id !== null) {
        $code = Discount::query()->findOrFail($order->discount_id)->code;
        $promos[$code]['orders'] = ($promos[$code]['orders'] ?? 0) + 1;
        $promos[$code]['discount'] = ($promos[$code]['discount'] ?? 0) + $discount;
        $promos[$code]['gmv'] = ($promos[$code]['gmv'] ?? 0) + $net;
        $promos[$code]['margin'] = ($promos[$code]['margin'] ?? 0) + $net - $cogs - $fee;
    }

    $margin = collect($exports['margin'])->firstWhere('No Order', $order->number);
    $ppn = collect($exports['ppn'])->firstWhere('No Order', $order->number);
    echo $order->number.' invoice='.$order->invoice_number.' captured='.$gross.' refunded='.$refund.' net='.$net.' COD remitted='.($order->cod_remitted_at !== null ? 'yes' : 'no').PHP_EOL;
    verify((string) $order->invoice_number, $margin['Invoice'] ?? null, $order->number.' margin invoice');
    verify($gross, (int) $margin['Bruto'], $order->number.' margin gross');
    verify($refund, (int) $margin['Refund'], $order->number.' margin refund');
    verify($net, (int) $margin['Net Revenue'], $order->number.' margin net');
    verify($net - $cogs - $fee, (int) $margin['Gross Profit'], $order->number.' gross profit');
    verify((string) $order->invoice_number, $ppn['Invoice'] ?? null, $order->number.' PPN invoice');
    verify($dpp, (int) $ppn['DPP'], $order->number.' DPP');
    verify($net - $dpp, (int) $ppn['PPN 11%'], $order->number.' PPN');
}

foreach ($channels as $name => $expected) {
    $row = collect($exports['settlement'])->firstWhere('Metode Pembayaran', $name);
    verify($expected['orders'], (int) ($row['Pesanan'] ?? 0), $name.' settled orders');
    verify($expected['gross'], (int) $row['Bruto'], $name.' settled gross');
    verify($expected['fee'], (int) $row['Biaya Gateway'], $name.' gateway fees');
    verify($expected['gross'] - $expected['fee'], (int) $row['Net Settlement'], $name.' net settlement');
}
foreach ($promos as $code => $expected) {
    $row = collect($exports['promo'])->firstWhere('Kode Promo', $code);
    verify($expected['orders'], (int) ($row['Pesanan Dibayar'] ?? 0), $code.' promo orders');
    verify($expected['discount'], (int) $row['Total Diskon'], $code.' promo discount');
    verify($expected['gmv'], (int) $row['GMV Teratribusi'], $code.' promo GMV');
    verify($expected['margin'], (int) $row['Margin Bersih'], $code.' promo margin');
}
echo 'Reconciled all eight exports'.PHP_EOL;
