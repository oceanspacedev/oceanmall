<?php

declare(strict_types=1);

/**
 * The second session of a PostgreSQL race replay (Tests\PostgresRaceTestCase):
 * a cart change in a PHP runtime of its own, so its PostgreSQL session can
 * wait on a row the test's session holds. Prints its backend pid, then what
 * happened, as JSON lines. Refuses any database the replay may not wipe.
 *
 * Usage: php cart-race-actor.php apply-coupon <cart id> <discount id>
 *        php cart-race-actor.php remove-line <cart id> <line id>
 */

use App\Actions\Cart\ApplyCartCoupon;
use App\Actions\Cart\ChangeCartLines;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Discount;
use Tests\Support\DisposablePostgres;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$refusal = $app->environment('testing')
    ? DisposablePostgres::refusal(DisposablePostgres::resolvedConnection(), getenv(DisposablePostgres::OPT_IN))
    : 'Runs only with APP_ENV=testing.';

if ($refusal !== null) {
    fwrite(STDERR, $refusal.PHP_EOL);
    exit(2);
}

Http::preventStrayRequests();
[, $action, $cartId, $subjectId] = $argv;

echo json_encode(['pid' => (int) DB::scalar('select pg_backend_pid()')]), PHP_EOL;

try {
    $cart = Cart::query()->findOrFail($cartId);
    $outcome = match ($action) {
        'apply-coupon' => resolve(ApplyCartCoupon::class)->handle($cart, Discount::query()->findOrFail($subjectId)),
        'remove-line' => resolve(ChangeCartLines::class)->remove($cart, (int) $subjectId),
    };
    $result = ['outcome' => $outcome instanceof UnitEnum ? $outcome->name : var_export($outcome, true)];
} catch (QueryException $e) {
    $result = ['error' => $e::class, 'sqlstate' => (string) ($e->errorInfo[0] ?? $e->getCode()), 'message' => $e->getMessage()];
} catch (Throwable $e) {
    $result = ['error' => $e::class, 'message' => $e->getMessage()];
}

echo json_encode($result), PHP_EOL;
