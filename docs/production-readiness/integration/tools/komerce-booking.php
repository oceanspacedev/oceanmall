<?php

declare(strict_types=1);

/*
 | Integration candidate: what Komerce booked for an order, next to what the
 | customer was charged at checkout. Reads only; Shipping Delivery must be the sandbox.
 |
 |   php docs/production-readiness/integration/tools/komerce-booking.php ORD-...
 */

use App\Integrations\Komerce\Services\ShippingDeliveryClient;
use App\Models\OrderShipment;
use Illuminate\Contracts\Console\Kernel;
use Shopper\Core\Models\Order;

$root = dirname(__DIR__, 4);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (parse_url((string) config('komerce.rajaongkir.delivery_base_url'), PHP_URL_HOST) !== 'api-sandbox.collaborator.komerce.id') {
    throw new RuntimeException('Shipping Delivery must use the sandbox.');
}

$order = Order::query()->with(['items', 'paymentMethod'])->where('number', (string) ($argv[1] ?? ''))->firstOrFail();
$client = resolve(ShippingDeliveryClient::class);

$lines = (int) $order->items->sum(static fn ($item): int => (int) $item->unit_price_amount * (int) $item->quantity);
$shipments = OrderShipment::query()->where('order_id', $order->id)->orderBy('id')->get();

$booked = $shipments->map(static function (OrderShipment $shipment) use ($client): array {
    $row = [];
    if (filled($shipment->external_reference)) {
        $response = $client->detailOrder((string) $shipment->external_reference);
        $row = (array) (data_get($response, 'data.0') ?? data_get($response, 'data') ?? []);
    }

    return [
        'shipment' => $shipment->id,
        'status' => $shipment->status,
        'cost' => (int) $shipment->cost,
        'awb' => $shipment->awb,
        'fulfillment_error' => data_get($shipment->metadata, 'komerce.fulfillment_error') ?? data_get($shipment->metadata, 'fulfillment_error'),
        'komerce' => array_intersect_key($row, array_flip([
            'order_no', 'order_status', 'awb', 'payment_method', 'shipping', 'shipping_type',
            'shipping_cost', 'service_fee', 'grand_total', 'cod_value',
        ])),
    ];
})->all();

$bookedTotal = array_sum(array_map(static fn (array $b): int => (int) ($b['komerce']['grand_total'] ?? 0), $booked));
$bookedCod = array_sum(array_map(static fn (array $b): int => (int) ($b['komerce']['cod_value'] ?? 0), $booked));

echo json_encode([
    'order' => $order->number,
    'payment_method' => $order->paymentMethod?->title,
    'status' => $order->status,
    'payment_status' => $order->payment_status,
    'coupon' => $order->discount_code ?? null,
    'checkout_total' => (int) $order->price_amount,
    'order_lines' => $lines,
    'shipping' => (int) $shipments->sum('cost'),
    'shipments' => $booked,
    'komerce_grand_total' => $bookedTotal,
    'komerce_cod_value' => $bookedCod,
    'grand_total_equals_checkout_total' => $bookedTotal === (int) $order->price_amount,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL;
