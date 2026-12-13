<?php

declare(strict_types=1);

/**
 * The second session of CouponReplacementDuringOrderPostgresTest. It puts
 * another coupon on the cart (ApplyCartCoupon) in a PHP runtime of its own,
 * so its PostgreSQL session can wait on a row the test's session holds.
 * Prints its backend pid, then what happened, as JSON lines.
 *
 * Usage: php coupon-replacement-actor.php <cart id> <discount id>
 */

use App\Actions\Cart\ApplyCartCoupon;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Discount;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || DB::getDriverName() !== 'pgsql'
    || ! in_array(DB::connection()->getConfig('host'), ['127.0.0.1', 'localhost', '::1'], true)) {
    fwrite(STDERR, "Expected the loopback PostgreSQL test database.\n");
    exit(2);
}

Http::preventStrayRequests();
[, $cartId, $discountId] = $argv;

echo json_encode(['pid' => (int) DB::scalar('select pg_backend_pid()')]), PHP_EOL;

try {
    $outcome = resolve(ApplyCartCoupon::class)->handle(
        Cart::query()->findOrFail($cartId),
        Discount::query()->findOrFail($discountId),
    );
    $result = ['outcome' => $outcome instanceof UnitEnum ? $outcome->name : var_export($outcome, true)];
} catch (QueryException $e) {
    $result = ['error' => $e::class, 'sqlstate' => (string) ($e->errorInfo[0] ?? $e->getCode()), 'message' => $e->getMessage()];
} catch (Throwable $e) {
    $result = ['error' => $e::class, 'message' => $e->getMessage()];
}

echo json_encode($result), PHP_EOL;
