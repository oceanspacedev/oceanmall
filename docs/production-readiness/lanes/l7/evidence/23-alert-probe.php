<?php

declare(strict_types=1);

use App\Livewire\Shopper\Dashboard\OperationalAlerts;
use App\Support\ProviderQuotaRegistry;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 5);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDriverName() !== 'pgsql'
    || DB::selectOne('select current_database() as db')->db !== 'oceanmall_l7_parity') {
    throw new RuntimeException('This probe requires the L7 parity database.');
}

Carbon::setTestNow('2026-12-11 12:00:00');
DB::beginTransaction();
try {
    // PG resolves this name to a session-local table until rollback. No order events or public writes.
    DB::statement('create temporary table sh_orders on commit drop as
        select status, payment_status, shipping_status, created_at, paid_at, deleted_at
        from public.sh_orders with no data');
    if (! DB::selectOne("select 'sh_orders'::regclass = 'pg_temp.sh_orders'::regclass as isolated")->isolated) {
        throw new RuntimeException('Temporary order table is not visible.');
    }

    $count = static fn (): int => (new OperationalAlerts)->render(new ProviderQuotaRegistry)
        ->getData()['overdueShipments'];
    if ($count() !== 0) {
        throw new RuntimeException('Non-empty baseline.');
    }

    $expected = 0;
    foreach ([
        // label, order state, payment, shipping, paid and created age (hours), expected delta
        ['overdue', 'processing', 'paid', 'unfulfilled', 30, 48, 1],
        ['shipped', 'processing', 'paid', 'shipped', 30, 48, 0],
        ['cancelled', 'cancelled', 'paid', 'unfulfilled', 30, 48, 0],
        ['unpaid', 'processing', 'pending', 'unfulfilled', null, 48, 0],
        ['recent payment on older order', 'processing', 'paid', 'unfulfilled', 2, 48, 0],
        ['exactly 24 hours', 'processing', 'paid', 'unfulfilled', 24, 48, 0],
        ['legacy paid date missing', 'processing', 'paid', 'unfulfilled', null, 30, 1],
        ['legacy recent', 'processing', 'paid', 'unfulfilled', null, 2, 0],
    ] as [$label, $status, $payment, $shipping, $paidAge, $createdAge, $delta]) {
        DB::table('pg_temp.sh_orders')->insert([
            'status' => $status, 'payment_status' => $payment, 'shipping_status' => $shipping,
            'paid_at' => $paidAge === null ? null : now()->subHours($paidAge),
            'created_at' => now()->subHours($createdAge),
        ]);
        $actual = $count();
        $expected += $delta;
        printf("%s: expected=%d actual=%d\n", $label, $expected, $actual);
        if ($actual !== $expected) {
            throw new RuntimeException("Unexpected count for $label.");
        }
    }
} finally {
    DB::rollBack();
    Carbon::setTestNow();
}
