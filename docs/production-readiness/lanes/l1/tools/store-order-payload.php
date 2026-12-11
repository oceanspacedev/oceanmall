<?php

declare(strict_types=1);

/*
 | Lane L1: the Komerce Store Order money an order's shipments send (the payload
 | KomerceDeliveryFulfillment builds for the booking), without personal fields.
 |
 |   php docs/production-readiness/lanes/l1/tools/store-order-payload.php ORD-...
 */

$root = dirname(__DIR__, 5);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$order = Shopper\Core\Models\Order::query()->where('number', (string) ($argv[1] ?? ''))->firstOrFail();
$fulfillment = resolve(App\Integrations\Komerce\Services\KomerceDeliveryFulfillment::class);

foreach (App\Models\OrderShipment::query()->where('order_id', $order->id)->get() as $shipment) {
    $payload = $fulfillment->storeOrderPayload($shipment);
    echo json_encode([
        'shipment' => $shipment->id,
        'shipping' => $payload['shipping'].' '.$payload['shipping_type'],
        'shipping_cost' => $payload['shipping_cost'],
        'shipping_cashback' => $payload['shipping_cashback'],
        'service_fee' => $payload['service_fee'],
        'grand_total' => $payload['grand_total'],
        'cod_value' => $payload['cod_value'],
        'order_details' => array_map(static fn (array $d): array => array_intersect_key($d, array_flip(['product_variant_name', 'product_price', 'qty', 'subtotal'])), $payload['order_details']),
    ], JSON_PRETTY_PRINT).PHP_EOL;
}
