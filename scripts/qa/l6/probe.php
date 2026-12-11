<?php

declare(strict_types=1);

/*
 * One actor of an L6 concurrency probe, run as its own process against the L6
 * probe app (scripts/qa/l6/env.sh). Customer steps go through the real mobile
 * API over HTTP, Komerce callbacks through the real signed webhook route, and
 * staff steps call the same action the cpanel button calls (named per
 * command), since a Livewire click cannot be scripted from a shell.
 *
 *   php scripts/qa/l6/probe.php <command> [args]
 *
 * Setup:    customer <email> | product <sku> <stock> [price] | coupon <code> <usage_limit>
 *           expire-now <order>   (moves the stored payment expiry into the past: "time passes")
 * Customer: login <email> | prepare <token> <product_id> <qty> [coupon]
 *           place <token> <payment_method_id> | checkout <token> <product_id> <qty> <payment_method_id> [coupon]
 *           retry <token> <order> | retry-direct <order> | cancel <token> <order>
 * Komerce:  webhook <payment_id> [PAID] | qr-webhook <history_id> | reconcile <order>
 * Staff:    staff-cancel <order> | refund <order> <amount> | make-return <order> | restock <return_id>
 * Read:     state <order> | payment-id <order> | stock <product_id> | coupon-use <code>
 *
 * Options: --wait-for=FILE starts the command only once FILE exists.
 * --pause-before-sql=REGEX holds this process before the first SQL
 * statement matching REGEX until the file named by --gate is deleted (it
 * writes <gate>.arrived when it gets there).
 */

use App\Actions\Cpanel\ProcessReturnRequest;
use App\Actions\Orders\CancelOrderWithProviders;
use App\Actions\Orders\RecordOrderRefund;
use App\Actions\Orders\RetryOrderPayment;
use App\Integrations\Komerce\Actions\Payment\SyncKomercePaymentStatus;
use App\Integrations\Komerce\Support\KomerceCallbackSignature;
use App\Models\OrderReturnRequest;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\Product;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('local')
    || DB::getDriverName() !== 'pgsql'
    || ! str_starts_with(DB::connection()->getDatabaseName(), 'oceanmall_l6_')
    || DB::connection()->getConfig('host') !== '127.0.0.1'
    || ! str_starts_with((string) getenv('L6_URL'), 'http://127.0.0.1:')
    || config('komerce.payment_base_url') !== getenv('L6_FAKE_URL').'/user'
    || config('komerce.qrisly_base_url') !== getenv('L6_FAKE_URL').'/user'
    || parse_url((string) getenv('L6_FAKE_URL'), PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('L6 probes require the lane PostgreSQL database and loopback provider.');
}

$args = array_values(array_filter(array_slice($argv, 1), static fn (string $a): bool => ! str_starts_with($a, '--')));
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)=(.*)$/s', $a, $m) === 1) {
        $opts[$m[1]] = $m[2];
    }
}

if (isset($opts['pause-before-sql'], $opts['gate'])) {
    $pattern = $opts['pause-before-sql'];
    $gate = $opts['gate'];
    $paused = false;
    DB::connection()->beforeExecuting(static function (string $query) use ($pattern, $gate, &$paused): void {
        if ($paused || preg_match($pattern, $query) !== 1) {
            return;
        }
        $paused = true;
        touch($gate.'.arrived');
        $until = microtime(true) + 120;
        while (is_file($gate) && microtime(true) < $until) {
            usleep(20_000);
            clearstatcache(true, $gate);
        }
    });
}

// --wait-for=<file>: bootstrapped and ready, start only once <file> exists,
// so several actor processes hit the app at the same moment.
if (isset($opts['wait-for'])) {
    $until = microtime(true) + 120;
    while (! is_file($opts['wait-for']) && microtime(true) < $until) {
        usleep(5_000);
        clearstatcache(true, $opts['wait-for']);
    }
}

$base = rtrim((string) getenv('L6_URL'), '/');
$api = static fn (?string $token = null) => Http::baseUrl($base.'/api/v1')
    ->acceptJson()
    ->timeout(120)
    ->withHeaders(['X-Device' => 'l6-probe'])
    ->when($token !== null, static fn ($http) => $http->withToken($token));

$out = static function (mixed $value): void {
    echo (is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES)).PHP_EOL;
};

$order = static fn (string $number): Order => Order::query()->where('number', $number)->firstOrFail();

$prepare = static function (string $token, int $productId, int $qty, ?string $coupon) use ($api): void {
    $api($token)->delete('/cart');
    $api($token)->post('/cart/items', ['product_id' => $productId, 'quantity' => $qty, 'replace' => true])->throw();
    if ($coupon !== null && $coupon !== '') {
        $api($token)->post('/cart/coupon', ['code' => $coupon])->throw();
    }
    $api($token)->post('/checkout/shipping-address', [
        'first_name' => 'Probe', 'last_name' => 'L6', 'street_address' => 'Jl. Probe No. 6',
        'postal_code' => '45111', 'city' => 'Cirebon', 'state' => 'Jawa Barat', 'phone_number' => '081200000006',
    ])->throw();
    $rates = (array) $api($token)->get('/checkout')->throw()->json('data.shipping_rates');
    $code = $rates[0]['service_code'] ?? $rates[0]['id'] ?? null;
    if ($code === null) {
        throw new RuntimeException('no shipping rate offered: '.json_encode($rates));
    }
    $api($token)->post('/checkout/shipping-option', ['service_code' => $code])->throw();
};

$place = static function (string $token, int $methodId) use ($api): array {
    $response = $api($token)->post('/checkout/place-order', ['payment_method_id' => $methodId]);

    return ['http' => $response->status(), 'order' => $response->json('data.order.number') ?? $response->json('data.number'), 'message' => $response->json('message')];
};

$command = $args[0] ?? '';

switch ($command) {
    case 'customer':
        $email = $args[1];
        $user = User::query()->firstOrCreate(['email' => $email], [
            'first_name' => 'Probe', 'last_name' => Str::before($email, '@'),
            'password' => Hash::make('password123'),
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $out((string) $user->id);
        break;

    case 'product':
        [$sku, $stock, $price] = [$args[1], (int) $args[2], (int) ($args[3] ?? 100000)];
        $product = Product::query()->where('sku', $sku)->first();
        if (! $product instanceof Product) {
            $product = Product::query()->create([
                'name' => 'L6 probe '.$sku, 'slug' => 'l6-probe-'.Str::slug($sku), 'sku' => $sku,
                'type' => 'standard', 'is_visible' => true, 'published_at' => now()->subDay(),
                'weight_value' => 500, 'weight_unit' => 'g',
            ]);
            $product->prices()->create(['amount' => $price, 'currency_id' => DB::table(shopper_table('currencies'))->where('code', 'IDR')->value('id')]);
        }
        $current = (int) InventoryHistory::query()->where('stockable_type', $product->getMorphClass())->where('stockable_id', $product->id)->sum('quantity');
        if ($current !== $stock) {
            $product->mutateStock(1, $stock - $current, $current, 'l6_probe_setup', 'L6 probe stock');
        }
        $out((string) $product->id);
        break;

    case 'coupon':
        [$code, $limit] = [$args[1], (int) $args[2]];
        $discount = Discount::query()->updateOrCreate(['code' => $code], [
            'is_active' => true, 'type' => 'percentage', 'value' => 10, 'apply_to' => 'order',
            'min_required' => 'none', 'eligibility' => 'everyone', 'usage_limit' => $limit,
            'total_use' => 0, 'start_at' => now()->subDay(), 'zone_id' => DB::table(shopper_table('zones'))->value('id'),
        ]);
        $out((string) $discount->id);
        break;

    case 'login':
        $response = $api()->post('/auth/login', ['email' => $args[1], 'password' => 'password123', 'device_name' => 'l6-probe'])->throw();
        $out((string) ($response->json('data.token') ?? $response->json('token')));
        break;

    case 'prepare':
        $prepare($args[1], (int) $args[2], (int) $args[3], $args[4] ?? null);
        $out('prepared');
        break;

    case 'place':
        $out($place($args[1], (int) $args[2]));
        break;

    case 'checkout':
        $prepare($args[1], (int) $args[2], (int) $args[3], $args[5] ?? null);
        $out($place($args[1], (int) $args[4]));
        break;

    case 'retry':
        $response = $api($args[1])->post('/orders/'.$args[2].'/retry-payment');
        $out(['http' => $response->status(), 'payment_id' => $response->json('data.payment.payment_id') ?? $response->json('data.payment_action.data.payment_id'), 'message' => $response->json('message')]);
        break;

    case 'retry-direct':
        // What POST /api/v1/orders/{number}/retry-payment runs, in this process
        // so --pause-before-sql can hold it.
        try {
            $action = resolve(RetryOrderPayment::class)->handle($order($args[1]));
            $out(['created' => data_get($action, 'data.payment_id')]);
        } catch (Throwable $e) {
            $out(['refused' => $e->getMessage()]);
        }
        break;

    case 'cancel':
        $response = $api($args[1])->post('/orders/'.$args[2].'/cancel', ['reason' => 'L6 probe']);
        $out(['http' => $response->status(), 'message' => $response->json('message')]);
        break;

    case 'webhook':
        $body = json_encode(['payment_id' => $args[1], 'status' => $args[2] ?? 'PAID'], JSON_THROW_ON_ERROR);
        $response = Http::withBody($body, 'application/json')->acceptJson()->timeout(120)
            ->withHeaders(['X-Callback-Api-Key' => KomerceCallbackSignature::sign($body, (string) config('komerce.webhook_secret'))])
            ->post($base.'/webhooks/komerce/payment');
        $out(['http' => $response->status(), 'body' => $response->json()]);
        break;

    case 'qr-webhook':
        $response = Http::acceptJson()->timeout(120)->post($base.'/webhooks/komerce/qrisly', ['event' => 'payment.success', 'data' => ['history_id' => $args[1], 'status' => 'paid']]);
        $out(['http' => $response->status(), 'body' => $response->json()]);
        break;

    case 'reconcile':
        $out(['verdict' => resolve(SyncKomercePaymentStatus::class)->reconcile($order($args[1]))]);
        break;

    case 'staff-cancel':
        // cpanel OrderDetail::cancelOrderAction() calls exactly this.
        $admin = User::query()->where('email', 'admin@oceanmall.test')->firstOrFail();
        try {
            $result = resolve(CancelOrderWithProviders::class)->handle($order($args[1]), true, 'L6 probe staff cancel', $admin);
            $out(['status' => $result->status->value, 'payment' => $result->payment_status->value]);
        } catch (Throwable $e) {
            $out(['error' => $e->getMessage()]);
        }
        break;

    case 'refund':
        // cpanel refund form calls RecordOrderRefund::handle.
        $admin = User::query()->where('email', 'admin@oceanmall.test')->firstOrFail();
        try {
            $refund = resolve(RecordOrderRefund::class)->handle($order($args[1]), (int) $args[2], 'L6 probe refund', $admin);
            $out(['refund' => $refund->id]);
        } catch (Throwable $e) {
            $out(['error' => $e->getMessage()]);
        }
        break;

    case 'make-return':
        // A customer return of every item of a paid order, approved by staff.
        $target = $order($args[1]);
        $return = OrderReturnRequest::query()->create([
            'order_id' => $target->id, 'user_id' => $target->customer_id,
            'status' => OrderReturnRequest::STATUS_APPROVED, 'reason' => 'L6 probe',
            'items' => $target->items()->get()->map(static fn ($item): array => ['order_item_id' => $item->id, 'qty' => (int) $item->quantity])->all(),
        ]);
        $out((string) $return->id);
        break;

    case 'restock':
        // cpanel OrderReturns "restock" calls ProcessReturnRequest::restock.
        $admin = User::query()->where('email', 'admin@oceanmall.test')->firstOrFail();
        try {
            $return = resolve(ProcessReturnRequest::class)->restock(OrderReturnRequest::query()->findOrFail((int) $args[1]), $admin);
            $out(['status' => $return->status]);
        } catch (Throwable $e) {
            $out(['error' => $e->getMessage()]);
        }
        break;

    case 'stock':
        $out((string) InventoryHistory::query()->where('stockable_type', (new Product)->getMorphClass())->where('stockable_id', (int) $args[1])->sum('quantity'));
        break;

    case 'coupon-use':
        $discount = Discount::query()->where('code', $args[1])->firstOrFail();
        $out(['total_use' => (int) $discount->total_use, 'usage_limit' => (int) $discount->usage_limit,
            'orders_holding_it' => Order::query()->where('discount_id', $discount->id)->count()]);
        break;

    case 'expire-now':
        $target = $order($args[1]);
        $meta = json_decode((string) $target->getRawOriginal('metadata'), true) ?: [];
        $past = now()->subMinutes(5)->toDateTimeString();
        data_set($meta, 'komerce.expiry_date', $past);
        data_set($meta, 'komerce.payment_instructions.expiry_date', $past);
        $target->forceFill(['metadata' => json_encode($meta)])->save();
        foreach ($target->paymentTransactions()->get() as $tx) {
            $txMeta = is_array($tx->metadata) ? $tx->metadata : [];
            $txMeta['expiry_date'] = $past;
            $tx->forceFill(['metadata' => $txMeta])->save();
        }
        $out('expired at '.$past);
        break;

    case 'payment-id':
        $meta = json_decode((string) $order($args[1])->getRawOriginal('metadata'), true) ?: [];
        $out((string) (data_get($meta, 'komerce.payment_ref') ?? ''));
        break;

    case 'state':
        $target = $order($args[1]);
        $meta = json_decode((string) $target->getRawOriginal('metadata'), true) ?: [];
        $out([
            'order' => $target->number,
            'status' => $target->status->value,
            'payment_status' => $target->payment_status->value,
            'price_amount' => (int) $target->price_amount,
            'discount_id' => $target->discount_id,
            'payment_ref' => data_get($meta, 'komerce.payment_ref'),
            'stock_released_at' => data_get($meta, 'stock_released_at'),
            'transactions' => $target->paymentTransactions()->orderBy('id')->get()->map(static fn ($t): array => [
                'ref' => $t->reference, 'type' => $t->type->value, 'status' => $t->status->value, 'amount' => (int) $t->amount,
            ])->all(),
            'disputes' => DB::table('payment_disputes')->where('order_id', $target->id)->orderBy('id')->get(['type', 'reference', 'amount'])->all(),
            'stock_movements' => InventoryHistory::query()->where('reference_type', $target->getMorphClass())->where('reference_id', $target->id)->orderBy('id')->get(['stockable_id', 'quantity', 'event'])->toArray(),
            'invoice_number' => $target->invoice_number,
            'notifications' => DB::table('notifications')->where('data', 'like', '%'.$target->number.'%')->orderBy('created_at')->pluck('data')
                ->map(static fn (string $data): string => (string) (json_decode($data, true)['type'] ?? '?'))->all(),
        ]);
        break;

    default:
        fwrite(STDERR, "unknown command {$command}\n");
        exit(2);
}
