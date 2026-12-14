<?php

declare(strict_types=1);

use App\Actions\Cpanel\VerifyPaymentProof;
use App\Actions\Orders\RecordOrderRefund;
use App\Integrations\Komerce\Services\ShippingDeliveryClient;
use App\Models\OrderNote;
use App\Models\OrderPaymentProof;
use App\Models\OrderReturnRequest;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\User;
use App\Shipping\InventoryOrigins;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderRefund;
use Shopper\Payment\Models\PaymentTransaction;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->isLocal() || config('database.connections.pgsql.database') !== 'oceanmall_l2_cod_finance') {
    throw new RuntimeException('This command requires the isolated L2 database.');
}

$mode = $argv[2] ?? '';
if ($mode === 'seed-partial-refund-proof') {
    $staff = User::query()->where('email', 'admin@oceanmall.test')->firstOrFail();
    $customer = User::query()->where('email', 'customer@oceanmall.test')->firstOrFail();
    $method = PaymentMethod::query()->where('driver', 'manual')->where('is_enabled', true)->firstOrFail();
    $order = Order::factory()->create([
        'customer_id' => $customer->id,
        'payment_method_id' => $method->id,
        'status' => OrderStatus::Processing,
        'payment_status' => PaymentStatus::Pending,
        'price_amount' => 250000,
        'currency_code' => 'IDR',
    ]);
    $verify = resolve(VerifyPaymentProof::class);
    $first = OrderPaymentProof::query()->create([
        'order_id' => $order->id,
        'user_id' => $staff->id,
        'status' => OrderPaymentProof::STATUS_PENDING,
        'transfer_amount' => 250000,
        'sender_name' => 'Readiness',
        'sender_bank' => 'BCA',
        'disk' => 'local',
        'path' => 'proofs/readiness-first.jpg',
        'original_name' => 'readiness-first.jpg',
        'mime_type' => 'image/jpeg',
        'size' => 1200,
    ]);
    $second = OrderPaymentProof::query()->create([
        'order_id' => $order->id,
        'user_id' => $staff->id,
        'status' => OrderPaymentProof::STATUS_PENDING,
        'transfer_amount' => 250000,
        'sender_name' => 'Readiness',
        'sender_bank' => 'BCA',
        'disk' => 'local',
        'path' => 'proofs/readiness-second.jpg',
        'original_name' => 'readiness-second.jpg',
        'mime_type' => 'image/jpeg',
        'size' => 1200,
    ]);
    $verify->approve($first, $staff, 250000, 'READINESS-1');
    resolve(RecordOrderRefund::class)->handle($order->refresh(), 50000, 'Readiness partial refund', $staff);
    $order->refresh();

    echo json_encode([
        'order_id' => $order->id,
        'number' => $order->number,
        'payment_status' => $order->payment_status->value,
        'second_proof_id' => $second->id,
        'captures' => PaymentTransaction::query()->where('order_id', $order->id)->where('type', TransactionType::Capture)->count(),
    ], JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}

if (in_array($mode, ['seed-split-stock', 'restore-split-stock'], true)) {
    $first = Inventory::query()->findOrFail(1);
    $second = Inventory::query()->where('code', 'l2-split')->first();
    if ($second === null) {
        $second = $first->replicate();
        $second->forceFill([
            'code' => 'l2-split',
            'name' => 'Gudang QA L2',
            'email' => 'l2-split@oceanmall.test',
            'is_default' => false,
        ])->save();
        $origins = resolve(InventoryOrigins::class);
        foreach ($origins->allFor($first) as $driver => $originId) {
            $origins->put($second, $driver, $originId);
        }
    }

    [$from, $to] = $mode === 'seed-split-stock' ? [$first, $second] : [$second, $first];
    $product = Product::query()->where('slug', 'oraimo-car-charger-highway-15-dual-output-15-5w-occ-1152')->firstOrFail();
    DB::transaction(static function () use ($product, $from, $to): void {
        foreach ($product->variants as $variant) {
            $available = $variant->stockInventory($from->id);
            if ($available > 0) {
                $variant->mutateStock($from->id, -$available, $available, 'l2_qa_stock_transfer');
                $variant->mutateStock($to->id, $available, 0, 'l2_qa_stock_transfer');
            }
        }
    });
    echo "Prepared stock in {$to->name}.".PHP_EOL;
    exit;
}

$deleteCustomer = 'l2-delete@oceanmall.test';
if ($mode === 'seed-delete-customer') {
    User::query()->firstOrCreate(['email' => $deleteCustomer], [
        'first_name' => 'L2',
        'last_name' => 'Deletion',
        'password' => Hash::make('password123'),
        'email_verified_at' => now(),
    ]);
    exit;
}

$owner = User::query()->where('email', in_array($mode, ['delete-customer', 'retained'], true)
    ? $deleteCustomer
    : 'customer@oceanmall.test')->first();
$order = Order::query()->findOrFail((int) ($argv[1] ?? 0));
if ($mode === 'retained') {
    if ($owner !== null || $order->customer_id !== null || $order->shippingAddress?->last_name !== 'Finance') {
        throw new RuntimeException('Expected the disposable account to be deleted and its order retained.');
    }
} elseif ($owner === null || (int) $order->customer_id !== (int) $owner->id) {
    throw new RuntimeException('Order does not belong to the QA customer.');
}

if ($mode === 'age-return-order') {
    $order->timestamps = false;
    $order->forceFill(['updated_at' => now()->subDays(8)])->save();
}

$shipments = OrderShipment::query()->where('order_id', $order->id)->get();
$details = [
    'order' => $order->only(['id', 'number', 'status', 'payment_status', 'shipping_status', 'price_amount', 'invoice_number', 'paid_at', 'net_settlement', 'discount_id', 'cod_remitted_at', 'customer_id']),
    'shipments' => $shipments->map->only(['id', 'driver', 'carrier_code', 'service_code', 'status', 'awb', 'external_reference', 'cost']),
    'transactions' => PaymentTransaction::query()->where('order_id', $order->id)->get()->map->only(['type', 'status', 'amount', 'reference']),
    'proofs' => OrderPaymentProof::query()->where('order_id', $order->id)->get()->map->only(['id', 'status', 'original_name', 'transfer_amount', 'payment_transaction_id']),
    'returns' => OrderReturnRequest::query()->where('order_id', $order->id)->get()->map->only(['id', 'status', 'items', 'restock_inventory_id']),
    'refunds' => OrderRefund::query()->where('order_id', $order->id)->get()->map->only(['amount', 'status', 'reference']),
    'fulfillment_errors' => $shipments->map(static fn (OrderShipment $shipment): ?string =>
        data_get($shipment->metadata, 'fulfillment_error')
    )->filter()->values(),
    'stock' => InventoryHistory::query()->where('reference_type', $order->getMorphClass())->where('reference_id', $order->id)->get()->map->only(['event', 'quantity', 'inventory_id']),
    'coupon_uses' => Discount::query()->where('code', 'OCEAN10')->value('total_use'),
    'notes' => OrderNote::query()->where('order_id', $order->id)->get()->map->only(['type', 'body']),
];

if ($mode === 'sandbox') {
    if (parse_url(config('komerce.rajaongkir.delivery_base_url'), PHP_URL_HOST) !== 'api-sandbox.collaborator.komerce.id') {
        throw new RuntimeException('Shipping Delivery must use the sandbox.');
    }

    $provider = resolve(ShippingDeliveryClient::class)->detailOrder($shipments->sole()->external_reference);
    $row = data_get($provider, 'data.0') ?? data_get($provider, 'data');
    $details['sandbox'] = array_intersect_key($row, array_flip(['order_no', 'order_status', 'awb', 'cod_value', 'grand_total', 'payment_method', 'shipping', 'shipping_cost', 'service_fee']));
}

echo json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL;
