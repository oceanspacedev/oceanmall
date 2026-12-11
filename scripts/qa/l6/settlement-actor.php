<?php

declare(strict_types=1);

use App\Actions\Orders\MarkOrderPaid;
use App\Actions\Orders\RecordOrderRefund;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Shopper\Core\Models\Order;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::getDriverName() !== 'pgsql'
    || DB::connection()->getConfig('host') !== '127.0.0.1' || ! preg_match('/^l6_r3_[a-z0-9_]+$/D', DB::getDatabaseName())) {
    throw new RuntimeException('Expected a disposable loopback PostgreSQL test database.');
}
Http::preventStrayRequests();
[, $id, $driver, $reference, $state] = $argv;
$order = Order::query()->findOrFail($id);
if (resolve(MarkOrderPaid::class)->handle($order, $driver, $reference, 150000) !== MarkOrderPaid::HANDLED) {
    throw new RuntimeException('Settlement did not commit.');
}
if ($state !== 'paid') {
    resolve(RecordOrderRefund::class)->handle($order->fresh(), $state === 'partial' ? 75000 : 150000, 'Test refund', User::factory()->create());
}
echo DB::scalar('select pg_backend_pid()'), PHP_EOL;
