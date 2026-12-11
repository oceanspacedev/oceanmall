<?php

declare(strict_types=1);

namespace Tests\Feature\Komerce;

use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\Shipping\DispatchShipmentFulfillment;
use App\Integrations\Komerce\Actions\Payment\MarkOrderPaidFromKomerce;
use App\Integrations\Komerce\Jobs\CreateRajaOngkirDeliveryForShipment;
use App\Integrations\Komerce\Services\KomerceDeliveryFulfillment;
use App\Integrations\Komerce\Services\ShippingDeliveryClient;
use App\Integrations\Komerce\Shipping\RajaOngkirCourier;
use App\Jobs\FulfillOrderShipment;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Shipping\InventoryOrigins;
use App\Support\OrderShipmentOpsPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderAddress;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\OrderShipping;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;
use Tests\Feature\Komerce\Concerns\SignsKomercePaymentCallbacks;
use Tests\TestCase;
use Throwable;

final class ShippingDeliveryTest extends TestCase
{
    use RefreshDatabase;
    use SignsKomercePaymentCallbacks;

    private function fakeDeliveryConfig(): void
    {
        config()->set('komerce.shipping_delivery_api_key', 'test-komerce-key');
        config()->set('komerce.payment_api_key', 'test-komerce-key');
        config()->set('komerce.payment_base_url', 'https://payment.example.invalid/user');
        config()->set('komerce.rajaongkir.delivery_base_url', 'https://delivery.example.invalid');
        config()->set('komerce.pickup_time', '10:00:00');
        config()->set('komerce.pickup_vehicle', 'Motor');
    }

    /**
     * @param  array<string, mixed>  $routes
     */
    private function fakeDeliveryHttp(array $routes = []): void
    {
        Http::fake(array_merge([
            'https://delivery.example.invalid/order/api/v1/orders/print-label*' => Http::response([
                'meta' => [
                    'code' => 200,
                    'status' => 'success',
                    'message' => 'Generate Print Label Success',
                ],
                'data' => [
                    'path' => 'https://delivery.example.invalid/storage/label/RO-ORDER-001.pdf',
                ],
            ]),
        ], $routes));
    }

    public function test_delivery_client_posts_store_order_and_pickup_request(): void
    {
        $this->fakeDeliveryConfig();

        Http::fake([
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => [
                    'message' => 'Success Create New Order',
                    'code' => 201,
                    'status' => 'success',
                ],
                'data' => ['order_id' => 9999, 'order_no' => 'RO-ORDER-001'],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'meta' => [
                    'message' => 'Success Request Pickup',
                    'code' => 201,
                    'status' => 'success',
                ],
                'data' => [[
                    'status' => 'success',
                    'order_no' => 'RO-ORDER-001',
                    'awb' => 'JNE123456789',
                ]],
            ]),
        ]);

        $client = resolve(ShippingDeliveryClient::class);

        $storeResponse = $client->storeOrder(['order_date' => '2026-08-12']);
        $pickupResponse = $client->requestPickup([
            'pickup_date' => '2026-08-13',
            'pickup_time' => '10:00:00',
            'pickup_vehicle' => 'Motor',
            'orders' => [['order_no' => 'RO-ORDER-001']],
        ]);

        $this->assertSame(9999, data_get($storeResponse, 'data.order_id'));
        $this->assertSame('RO-ORDER-001', data_get($storeResponse, 'data.order_no'));
        $this->assertSame('JNE123456789', data_get($pickupResponse, 'data.0.awb'));

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://delivery.example.invalid/order/api/v1/orders/store'
                && $request->hasHeader('x-api-key', 'test-komerce-key')
                && data_get($request->data(), 'order_date') === '2026-08-12';
        });

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://delivery.example.invalid/order/api/v1/pickup/request'
                && $request->hasHeader('x-api-key', 'test-komerce-key')
                && data_get($request->data(), 'orders.0.order_no') === 'RO-ORDER-001'
                && data_get($request->data(), 'pickup_time') === '10:00:00';
        });
    }

    public function test_delivery_client_tracks_with_shipping_and_airway_bill_query_params(): void
    {
        $this->fakeDeliveryConfig();

        Http::fake([
            'https://delivery.example.invalid/order/api/v1/orders/history-airway-bill*' => Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => ['last_status' => 'ON_PROCESS', 'history' => []],
            ]),
        ]);

        resolve(ShippingDeliveryClient::class)->track('JNE123', 'JNE');

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'GET'
                && str_starts_with($request->url(), 'https://delivery.example.invalid/order/api/v1/orders/history-airway-bill')
                && $request['shipping'] === 'JNE'
                && $request['airway_bill'] === 'JNE123'
                && ! array_key_exists('awb', $request->data());
        });
    }

    public function test_delivery_job_creates_order_requests_pickup_and_stores_tracking(): void
    {
        $this->fakeDeliveryConfig();

        [$order, $shipment] = $this->createShipmentReadyForDelivery();

        $this->fakeDeliveryHttp([
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => [
                    'message' => 'Success Create New Order',
                    'code' => 201,
                    'status' => 'success',
                ],
                'data' => ['order_id' => 9999, 'order_no' => 'RO-ORDER-001'],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'meta' => [
                    'message' => 'Success Request Pickup',
                    'code' => 201,
                    'status' => 'success',
                ],
                'data' => [[
                    'status' => 'success',
                    'order_no' => 'RO-ORDER-001',
                    'awb' => 'JNE123456789',
                ]],
            ]),
        ]);

        resolve(CreateRajaOngkirDeliveryForShipment::class, [
            'orderShipmentId' => $shipment->id,
        ])->handle();

        $shipment->refresh();
        $this->assertSame('JNE123456789', $shipment->awb);
        $this->assertSame('JNE123456789', $shipment->tracking_number);
        $this->assertSame('labeled', $shipment->status);
        $this->assertSame('RO-ORDER-001', data_get($shipment->metadata, 'komerce.order_no'));
        $this->assertSame(
            'https://delivery.example.invalid/storage/label/RO-ORDER-001.pdf',
            data_get($shipment->metadata, 'komerce.label_url'),
        );

        $this->assertDatabaseHas((new OrderShipping)->getTable(), [
            'order_id' => $order->id,
            'tracking_number' => 'JNE123456789',
        ]);

        $order->refresh();
        $this->assertSame(ShippingStatus::Shipped, $order->shipping_status);

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return $request->method() === 'POST'
                && $request->url() === 'https://delivery.example.invalid/order/api/v1/orders/store'
                && data_get($payload, 'shipper_destination_id') === 501
                && data_get($payload, 'receiver_destination_id') === 152
                && data_get($payload, 'payment_method') === 'BANK TRANSFER'
                && data_get($payload, 'service_fee') === 0
                && data_get($payload, 'shipping_cashback') === 4500
                && data_get($payload, 'shipping') === 'JNE'
                && data_get($payload, 'shipping_type') === 'REG23'
                && data_get($payload, 'receiver_name') === 'Budi Santoso'
                && data_get($payload, 'receiver_phone') === '081234567890'
                && data_get($payload, 'receiver_address') === 'Jl. Merdeka 1, Jakarta, 10110'
                && data_get($payload, 'order_details.0.product_name') === 'Kopi Cirebon'
                && data_get($payload, 'order_details.0.qty') === 2
                && data_get($payload, 'order_details.0.product_weight') === 500
                && data_get($payload, 'order_details.0.product_width') === 12
                && data_get($payload, 'order_details.0.product_height') === 8
                && data_get($payload, 'order_details.0.product_length') === 20
                && ! array_key_exists('order_no', $payload)
                && ! array_key_exists('origin_id', $payload);
        });

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return $request->method() === 'POST'
                && $request->url() === 'https://delivery.example.invalid/order/api/v1/pickup/request'
                && data_get($payload, 'orders.0.order_no') === 'RO-ORDER-001'
                && data_get($payload, 'pickup_vehicle') === 'Motor'
                && data_get($payload, 'pickup_time') === '10:00'
                && isset($payload['pickup_date'], $payload['pickup_time'])
                && ! array_key_exists('order_no', $payload);
        });
    }

    public function test_delivery_job_persists_komerce_order_metadata_before_pickup(): void
    {
        $this->fakeDeliveryConfig();

        [, $shipment] = $this->createShipmentReadyForDelivery();

        $this->fakeDeliveryHttp([
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => [
                    'message' => 'Success Create New Order',
                    'code' => 201,
                    'status' => 'success',
                ],
                'data' => ['order_id' => 10001, 'order_no' => 'RO-ORDER-BEFORE-PICKUP'],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'success' => false,
            ], 500),
        ]);

        try {
            resolve(CreateRajaOngkirDeliveryForShipment::class, [
                'orderShipmentId' => $shipment->id,
            ])->handle();

            $this->fail('Expected pickup request failure.');
        } catch (RequestException) {
            $shipment->refresh();
        }

        $this->assertSame('10001', data_get($shipment->metadata, 'komerce.order_id'));
        $this->assertSame('RO-ORDER-BEFORE-PICKUP', data_get($shipment->metadata, 'komerce.order_no'));
        $this->assertNull(data_get($shipment->metadata, 'komerce.awb'));
        $this->assertNull($shipment->awb);
    }

    public function test_delivery_job_retry_uses_existing_komerce_order_no_without_storing_again(): void
    {
        $this->fakeDeliveryConfig();

        [, $shipment] = $this->createShipmentReadyForDelivery([
            'metadata' => [
                'komerce' => [
                    'order_id' => 10002,
                    'order_no' => 'RO-ORDER-RETRY',
                    'store_order_response' => [
                        'meta' => [
                            'message' => 'Success Create New Order',
                            'code' => 201,
                            'status' => 'success',
                        ],
                        'data' => [
                            'order_id' => 10002,
                            'order_no' => 'RO-ORDER-RETRY',
                        ],
                    ],
                ],
            ],
        ]);

        $this->fakeDeliveryHttp([
            'https://delivery.example.invalid/order/api/v1/orders/detail*' => Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => ['order_no' => 'RO-ORDER-RETRY'],
            ]),
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => ['code' => 201, 'status' => 'success'],
                'data' => ['order_id' => 99999, 'order_no' => 'RO-SHOULD-NOT-BE-USED'],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'meta' => [
                    'message' => 'Success Request Pickup',
                    'code' => 201,
                    'status' => 'success',
                ],
                'data' => [[
                    'status' => 'success',
                    'order_no' => 'RO-ORDER-RETRY',
                    'awb' => 'JNE-RETRY-AWB',
                ]],
            ]),
        ]);

        resolve(CreateRajaOngkirDeliveryForShipment::class, [
            'orderShipmentId' => $shipment->id,
        ])->handle();

        $shipment->refresh();
        $this->assertSame('JNE-RETRY-AWB', $shipment->awb);
        $this->assertSame('JNE-RETRY-AWB', $shipment->tracking_number);
        $this->assertSame('RO-ORDER-RETRY', data_get($shipment->metadata, 'komerce.order_no'));

        Http::assertNotSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://delivery.example.invalid/order/api/v1/orders/store';
        });

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return $request->method() === 'POST'
                && $request->url() === 'https://delivery.example.invalid/order/api/v1/pickup/request'
                && data_get($payload, 'orders.0.order_no') === 'RO-ORDER-RETRY'
                && data_get($payload, 'pickup_vehicle') === 'Motor'
                && isset($payload['pickup_date'], $payload['pickup_time']);
        });
    }

    public function test_delivery_job_rejects_failed_pickup_item_from_successful_http_response(): void
    {
        $this->fakeDeliveryConfig();

        [, $shipment] = $this->createShipmentReadyForDelivery();

        Http::fake([
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => [
                    'message' => 'Success Create New Order',
                    'code' => 201,
                    'status' => 'success',
                ],
                'data' => ['order_id' => 10003, 'order_no' => 'RO-PICKUP-FAILED'],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'meta' => [
                    'message' => 'Success Request Pickup',
                    'code' => 201,
                    'status' => 'success',
                ],
                'data' => [[
                    'status' => 'failed',
                    'order_no' => 'RO-PICKUP-FAILED',
                    'awb' => '',
                ]],
            ]),
        ]);

        try {
            resolve(CreateRajaOngkirDeliveryForShipment::class, [
                'orderShipmentId' => $shipment->id,
            ])->handle();

            $this->fail('Expected the failed pickup item to reject the delivery workflow.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('pickup failed', strtolower($exception->getMessage()));
        }

        $shipment->refresh();
        $this->assertSame('RO-PICKUP-FAILED', data_get($shipment->metadata, 'komerce.order_no'));
        $this->assertNull($shipment->awb);
        $this->assertNull($shipment->tracking_number);
        $this->assertSame('pending', $shipment->status);
    }

    public function test_delivery_job_skips_shipments_that_already_have_tracking(): void
    {
        $this->fakeDeliveryConfig();

        [, $shipment] = $this->createShipmentReadyForDelivery([
            'awb' => 'EXISTING-AWB',
            'tracking_number' => 'EXISTING-AWB',
        ]);

        Http::fake();

        resolve(CreateRajaOngkirDeliveryForShipment::class, [
            'orderShipmentId' => $shipment->id,
        ])->handle();

        Http::assertNothingSent();
        $this->assertSame('EXISTING-AWB', $shipment->refresh()->awb);
    }

    public function test_paid_komerce_transition_dispatches_delivery_job_per_shipment(): void
    {
        $this->fakeDeliveryConfig();
        Bus::fake();

        [$order, $firstShipment] = $this->createShipmentReadyForDelivery();
        $secondShipment = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $firstShipment->inventory_id,
            'carrier_code' => 'jnt',
            'service_code' => 'EZ',
            'status' => 'pending',
        ]);

        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'driver' => 'komerce',
            'type' => TransactionType::Initiate,
            'status' => TransactionStatus::Pending,
            'amount' => 100000,
            'currency_code' => 'IDR',
            'reference' => 'KOMPAY-1001',
        ]);

        Http::fake([
            'https://payment.example.invalid/user/api/v1/user/payment/status/KOMPAY-1001' => Http::response([
                'success' => true,
                'data' => [
                    'payment_id' => 'KOMPAY-1001',
                    'status' => 'PAID',
                    'amount' => 100000,
                ],
            ]),
        ]);

        $status = resolve(MarkOrderPaidFromKomerce::class)->handle('KOMPAY-1001');

        $this->assertSame('handled', $status);
        Bus::assertDispatched(FulfillOrderShipment::class, 2);
        Bus::assertDispatched(
            FulfillOrderShipment::class,
            fn (FulfillOrderShipment $job): bool => $job->orderShipmentId === $firstShipment->id,
        );
        Bus::assertDispatched(
            FulfillOrderShipment::class,
            fn (FulfillOrderShipment $job): bool => $job->orderShipmentId === $secondShipment->id,
        );
    }

    public function test_already_processed_leaves_unlabeled_shipments_to_the_generic_fulfilment_sweep(): void
    {
        $this->fakeDeliveryConfig();
        $this->fakeDeliveryHttp([
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => ['code' => 201, 'status' => 'success'],
                'data' => ['order_id' => 9999, 'order_no' => 'RO-ORDER-001'],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'meta' => ['code' => 201, 'status' => 'success'],
                'data' => [['status' => 'success', 'order_no' => 'RO-ORDER-001', 'awb' => 'JNE123456789']],
            ]),
        ]);

        [$order, $unlabeledShipment] = $this->createShipmentReadyForDelivery();

        // A second shipment that already has tracking — should NOT be re-dispatched
        $labeledShipment = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $unlabeledShipment->inventory_id,
            'carrier_code' => 'jnt',
            'service_code' => 'EZ',
            'status' => 'labeled',
            'awb' => 'EXISTING-AWB',
            'tracking_number' => 'EXISTING-TRK',
        ]);

        // Mark order as already Paid
        $order->update(['payment_status' => PaymentStatus::Paid]);

        Bus::fake();

        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'driver' => 'komerce',
            'type' => TransactionType::Capture,
            'status' => TransactionStatus::Success,
            'amount' => 100000,
            'currency_code' => 'IDR',
            'reference' => 'KOMPAY-ALREADY',
        ]);

        // No remote HTTP call needed since we return 'already_processed' before fetching remote status
        $status = resolve(MarkOrderPaidFromKomerce::class)->handle('KOMPAY-ALREADY');

        $this->assertSame('already_processed', $status);

        // The payment module never calls shipping itself (OrderPaid listeners
        // and the shipping:fulfill-paid schedule own fulfilment).
        Bus::assertNotDispatched(FulfillOrderShipment::class);

        // The generic sweep picks up only the unlabeled shipment.
        Artisan::call('shipping:fulfill-paid');
        $this->assertStringContainsString('Fulfilled 1 paid shipment(s); 0 failed', Artisan::output());

        $this->assertSame('JNE123456789', $unlabeledShipment->fresh()->awb);
        $this->assertSame('EXISTING-AWB', $labeledShipment->fresh()->awb);
    }

    /**
     * @param  array<string, mixed>  $shipmentOverrides
     * @return array{0: Order, 1: OrderShipment}
     */
    private function createShipmentReadyForDelivery(array $shipmentOverrides = []): array
    {
        $address = OrderAddress::query()->create([
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
            'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '10110',
            'city' => 'Jakarta',
            'phone' => '081234567890',
        ]);

        $order = Order::factory()->create([
            'number' => 'ORDER-1001',
            'price_amount' => 100000,
            'currency_code' => 'IDR',
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'shipping_address_id' => $address->id,
            'metadata' => json_encode([
                'komerce' => [
                    'payment_type' => 'bank_transfer',
                ],
                'shipping_address' => [
                    'country_id' => 1,
                    'rajaongkir_destination_id' => '152',
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        $inventory = Inventory::factory()->create([
            'name' => 'Gudang Cirebon',
            'email' => 'gudang@oceanmall.test',
            'phone_number' => '02311234567',
            'street_address' => 'Jl. Gudang 10',
            'street_address_plus' => null,
            'city' => 'Cirebon',
            'postal_code' => '45111',
            'rajaongkir_origin_id' => '501',
        ]);

        $shipment = OrderShipment::query()->create(array_merge([
            'order_id' => $order->id,
            'inventory_id' => $inventory->id,
            'carrier_code' => 'jne',
            'carrier_name' => 'JNE',
            'service_code' => 'REG',
            'service_name' => 'Reguler',
            'cost' => 18000,
            'currency_code' => 'IDR',
            'status' => 'pending',
            'metadata' => [
                'rate' => [
                    'provider' => 'shipping_delivery',
                    'shipping_name' => 'JNE',
                    'service_name' => 'REG23',
                    'shipping_cost' => 18000,
                    'shipping_cashback' => 4500,
                    'service_fee' => 0,
                    'additional_cost' => 0,
                    'grandtotal' => 118000,
                    'cod_value' => 0,
                    'insurance_value' => 0,
                ],
            ],
        ], $shipmentOverrides));

        $product = Product::factory()->standard()->create([
            'name' => 'Kopi Cirebon',
            'sku' => 'KOPI-CIREBON-500',
            'weight_value' => 500,
            'weight_unit' => 'g',
            'width_value' => 12,
            'width_unit' => 'cm',
            'height_value' => 8,
            'height_unit' => 'cm',
            'depth_value' => 20,
            'depth_unit' => 'cm',
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'product_type' => $product->getMorphClass(),
            'product_id' => $product->id,
            'quantity' => 2,
            'unit_price_amount' => 50000,
        ]);

        $shipment->lines()->create([
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'qty' => 2,
        ]);

        return [$order, $shipment];
    }

    public function test_delivery_job_fails_safely_when_official_tariff_data_is_unavailable(): void
    {
        $this->fakeDeliveryConfig();

        [, $shipment] = $this->createShipmentReadyForDelivery([
            'cost' => 0,
            'carrier_code' => '',
            'service_code' => '',
            'metadata' => null,
        ]);

        Http::fake([
            'https://delivery.example.invalid/tariff/api/v1/calculate*' => Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    'calculate_reguler' => [],
                    'calculate_cargo' => [],
                    'calculate_instant' => [],
                ],
            ]),
        ]);

        try {
            resolve(CreateRajaOngkirDeliveryForShipment::class, [
                'orderShipmentId' => $shipment->id,
            ])->handle();

            $this->fail('Expected delivery job to fail safely when official tariff data is unavailable.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Delivery calculate', $e->getMessage());
        }

        $shipment->refresh();
        $this->assertSame('pending', $shipment->status);
        $this->assertNull($shipment->awb);

        Http::assertNotSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://delivery.example.invalid/order/api/v1/orders/store';
        });
    }

    public function test_delivery_job_uses_official_delivery_calculate_cashback_not_cost_zero(): void
    {
        $this->fakeDeliveryConfig();

        [, $shipment] = $this->createShipmentReadyForDelivery([
            'metadata' => [
                'rate' => [
                    'carrier_code' => 'jne',
                    'carrier_name' => 'JNE',
                    'service_code' => 'jne:REG',
                    'service_name' => 'REG',
                    'amount' => 18000,
                    'currency' => 'IDR',
                ],
            ],
        ]);
        $shipment->inventory?->forceFill([
            'latitude' => '-6.7366',
            'longitude' => '108.5414',
        ])->save();
        $order = $shipment->order;
        $meta = json_decode((string) $order->metadata, true) ?: [];
        $meta['shipping_address']['rajaongkir_pin_point'] = '-6.2380,106.7830';
        $order->forceFill(['metadata' => json_encode($meta, JSON_THROW_ON_ERROR)])->save();

        $this->fakeDeliveryHttp([
            'https://delivery.example.invalid/tariff/api/v1/calculate*' => Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    'calculate_reguler' => [[
                        'shipping_name' => 'JNE',
                        'service_name' => 'REG',
                        'shipping_cost' => 18000,
                        'shipping_cashback' => 4500,
                        'service_fee' => 0,
                        'grandtotal' => 118000,
                    ]],
                    'calculate_cargo' => [],
                    'calculate_instant' => [],
                ],
            ]),
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => ['message' => 'Success Create New Order', 'code' => 201, 'status' => 'success'],
                'data' => ['order_id' => 8888, 'order_no' => 'RO-COST-001'],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'meta' => ['message' => 'Success Request Pickup', 'code' => 201, 'status' => 'success'],
                'data' => [[
                    'status' => 'success',
                    'order_no' => 'RO-COST-001',
                    'awb' => 'JNE-COST-AWB',
                ]],
            ]),
        ]);

        resolve(CreateRajaOngkirDeliveryForShipment::class, [
            'orderShipmentId' => $shipment->id,
        ])->handle();

        $shipment->refresh();
        $this->assertSame('JNE-COST-AWB', $shipment->awb);

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'GET'
                && str_contains($request->url(), '/tariff/api/v1/calculate');
        });
        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return $request->method() === 'POST'
                && $request->url() === 'https://delivery.example.invalid/order/api/v1/orders/store'
                && data_get($payload, 'shipping_cost') === 18000
                && data_get($payload, 'shipping_cashback') === 4500;
        });
    }

    public function test_cost_checkout_display_name_is_sent_as_official_delivery_courier(): void
    {
        $this->fakeDeliveryConfig();

        [, $shipment] = $this->createShipmentReadyForDelivery([
            'carrier_name' => 'Jalur Nugraha Ekakurir (JNE)',
            'service_code' => 'jne:REG',
            'service_name' => 'Layanan Reguler',
            'metadata' => [
                'rate' => [
                    'provider' => 'shipping_delivery',
                    'carrier_code' => 'jne',
                    'carrier_name' => 'Jalur Nugraha Ekakurir (JNE)',
                    'shipping_name' => 'JNE',
                    'service_code' => 'jne:REG',
                    'service_name' => 'REG',
                    'shipping_cost' => 18000,
                    'shipping_cashback' => 4500,
                    'service_fee' => 0,
                    'amount' => 18000,
                    'currency' => 'IDR',
                ],
            ],
        ]);

        $this->fakeDeliveryHttp([
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => ['message' => 'Success Create New Order', 'code' => 201, 'status' => 'success'],
                'data' => ['order_id' => 7777, 'order_no' => 'RO-MAP-001'],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'meta' => ['message' => 'Success Request Pickup', 'code' => 201, 'status' => 'success'],
                'data' => [[
                    'status' => 'success',
                    'order_no' => 'RO-MAP-001',
                    'awb' => 'JNE-MAP-AWB',
                ]],
            ]),
        ]);

        resolve(CreateRajaOngkirDeliveryForShipment::class, [
            'orderShipmentId' => $shipment->id,
        ])->handle();

        $this->assertSame('JNE', RajaOngkirCourier::deliveryName('jne', 'Jalur Nugraha Ekakurir (JNE)'));

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data();

            return $request->method() === 'POST'
                && $request->url() === 'https://delivery.example.invalid/order/api/v1/orders/store'
                && data_get($payload, 'shipping') === 'JNE'
                && data_get($payload, 'shipping_type') === 'REG';
        });
    }

    public function test_paid_order_without_shipments_creates_allocation_then_dispatches_delivery(): void
    {
        $this->fakeDeliveryConfig();
        Bus::fake();

        $address = OrderAddress::query()->create([
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
            'street_address' => 'Jl. Merdeka 1',
            'postal_code' => '10110',
            'city' => 'Jakarta',
            'phone' => '081234567890',
        ]);

        Inventory::factory()->create([
            'is_default' => true,
            'rajaongkir_origin_id' => '501',
        ]);

        $order = Order::factory()->create([
            'number' => 'ORDER-NO-SHIP',
            'price_amount' => 100000,
            'currency_code' => 'IDR',
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'shipping_address_id' => $address->id,
        ]);

        $product = Product::factory()->standard()->create();
        OrderItem::query()->create([
            'order_id' => $order->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'product_type' => $product->getMorphClass(),
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price_amount' => 100000,
        ]);

        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'driver' => 'komerce',
            'type' => TransactionType::Initiate,
            'status' => TransactionStatus::Pending,
            'amount' => 100000,
            'currency_code' => 'IDR',
            'reference' => 'KOMPAY-NO-SHIP',
        ]);

        Http::fake([
            'https://payment.example.invalid/user/api/v1/user/payment/status/KOMPAY-NO-SHIP' => Http::response([
                'success' => true,
                'data' => [
                    'payment_id' => 'KOMPAY-NO-SHIP',
                    'status' => 'PAID',
                    'amount' => 100000,
                ],
            ]),
        ]);

        $this->assertSame(0, OrderShipment::query()->where('order_id', $order->id)->count());

        $status = resolve(MarkOrderPaidFromKomerce::class)->handle('KOMPAY-NO-SHIP');

        $this->assertSame('handled', $status);
        $this->assertSame(1, OrderShipment::query()->where('order_id', $order->id)->count());
        Bus::assertDispatched(FulfillOrderShipment::class, 1);
    }

    public function test_paid_payment_webhook_creates_awb_label_and_shopper_shipping_record(): void
    {
        $this->fakeDeliveryConfig();
        config()->set('komerce.webhook_secret', 'webhook-secret');

        [$order, $shipment] = $this->createShipmentReadyForDelivery();

        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'driver' => 'komerce',
            'type' => TransactionType::Initiate,
            'status' => TransactionStatus::Pending,
            'amount' => 100000,
            'currency_code' => 'IDR',
            'reference' => 'KOMPAY-1001',
        ]);

        $this->fakeDeliveryHttp([
            'https://payment.example.invalid/user/api/v1/user/payment/status/KOMPAY-1001' => Http::response([
                'success' => true,
                'data' => [
                    'payment_id' => 'KOMPAY-1001',
                    'status' => 'PAID',
                    'amount' => 100000,
                ],
            ]),
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => ['message' => 'Success Create New Order', 'code' => 201, 'status' => 'success'],
                'data' => ['order_id' => 41001, 'order_no' => 'RO-WEBHOOK-1'],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'meta' => ['message' => 'Success Request Pickup', 'code' => 201, 'status' => 'success'],
                'data' => [[
                    'status' => 'success',
                    'order_no' => 'RO-WEBHOOK-1',
                    'awb' => 'JNE-WEBHOOK-1',
                ]],
            ]),
        ]);

        $this->postSignedKomercePaymentWebhook([
            'payment_id' => 'KOMPAY-1001',
            'order_id' => 'ORDER-1001',
            'status' => 'PAID',
            'amount' => 100000,
        ])
            ->assertOk()
            ->assertJson(['status' => 'handled']);

        $shipment->refresh();
        $order->refresh();

        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame('JNE-WEBHOOK-1', $shipment->awb);
        $this->assertSame('RO-WEBHOOK-1', data_get($shipment->metadata, 'komerce.order_no'));
        $this->assertNotEmpty(data_get($shipment->metadata, 'komerce.label_url'));
        $this->assertSame(ShippingStatus::Shipped, $order->shipping_status);
        $this->assertDatabaseHas((new OrderShipping)->getTable(), [
            'order_id' => $order->id,
            'tracking_number' => 'JNE-WEBHOOK-1',
        ]);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/orders/print-label'));
    }

    public function test_fulfill_paid_orders_command_issues_missing_awb(): void
    {
        $this->fakeDeliveryConfig();

        [, $shipment] = $this->createShipmentReadyForDelivery();
        $shipment->order?->update(['payment_status' => PaymentStatus::Paid]);

        $this->fakeDeliveryHttp([
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => ['message' => 'Success Create New Order', 'code' => 201, 'status' => 'success'],
                'data' => ['order_id' => 41002, 'order_no' => 'RO-CMD-1'],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'meta' => ['message' => 'Success Request Pickup', 'code' => 201, 'status' => 'success'],
                'data' => [[
                    'status' => 'success',
                    'order_no' => 'RO-CMD-1',
                    'awb' => 'JNE-CMD-1',
                ]],
            ]),
        ]);

        $this->artisan('komerce:fulfill-paid-orders')->assertSuccessful();

        $this->assertSame('JNE-CMD-1', $shipment->refresh()->awb);
    }

    public function test_delivery_job_persists_fulfillment_error_when_store_order_fails(): void
    {
        $this->fakeDeliveryConfig();

        [, $shipment] = $this->createShipmentReadyForDelivery();

        Http::fake([
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => ['status' => 'error', 'code' => 500, 'message' => 'origin invalid'],
            ], 500),
        ]);

        try {
            (new CreateRajaOngkirDeliveryForShipment((int) $shipment->id))->handle();
            $this->fail('Expected store-order failure.');
        } catch (Throwable) {
            $shipment->refresh();
        }

        $this->assertNull($shipment->awb);
        $this->assertNotEmpty(data_get($shipment->metadata, 'komerce.fulfillment_error'));
    }

    public function test_paid_delivery_dispatch_runs_only_after_the_payment_transaction_commits(): void
    {
        $this->fakeDeliveryConfig();

        [$order, $shipment] = $this->createShipmentReadyForDelivery();

        $this->fakeDeliveryHttp([
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => ['message' => 'Success Create New Order', 'code' => 201, 'status' => 'success'],
                'data' => ['order_id' => 41003, 'order_no' => 'RO-COMMIT-1'],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'meta' => ['message' => 'Success Request Pickup', 'code' => 201, 'status' => 'success'],
                'data' => [[
                    'status' => 'success',
                    'order_no' => 'RO-COMMIT-1',
                    'awb' => 'JNE-COMMIT-1',
                ]],
            ]),
        ]);

        DB::transaction(function () use ($order, $shipment): void {
            $order->update(['payment_status' => PaymentStatus::Paid]);
            resolve(DispatchShipmentFulfillment::class)->handle($order->refresh());
            $this->assertNull($shipment->fresh()->awb);
        });

        $this->assertSame('JNE-COMMIT-1', $shipment->fresh()->awb);
        $this->assertDatabaseHas((new OrderShipping)->getTable(), [
            'order_id' => $order->id,
            'tracking_number' => 'JNE-COMMIT-1',
        ]);
    }

    public function test_delivery_job_handles_pickup_success_when_awb_is_not_issued_yet(): void
    {
        $this->fakeDeliveryConfig();

        [$order, $shipment] = $this->createShipmentReadyForDelivery();

        Http::fake([
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => ['code' => 201, 'status' => 'success'],
                'data' => [
                    'order_id' => 19688,
                    'order_no' => 'KOM-JNT-001',
                ],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'meta' => ['message' => 'Success Request Pickup', 'code' => 201, 'status' => 'success'],
                'data' => [[
                    'status' => 'success',
                    'order_no' => 'KOM-JNT-001',
                    'awb' => '',
                ]],
            ]),
            'https://delivery.example.invalid/order/api/v1/orders/detail*' => Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    'order_no' => 'KOM-JNT-001',
                    'awb' => '',
                    'order_status' => 'Dipacking',
                ],
            ]),
        ]);

        resolve(CreateRajaOngkirDeliveryForShipment::class, [
            'orderShipmentId' => $shipment->id,
        ])->handle();

        $shipment->refresh();
        $this->assertNull($shipment->awb);
        $this->assertNull($shipment->tracking_number);
        $this->assertSame('pending', $shipment->status);
        $this->assertSame('KOM-JNT-001', data_get($shipment->metadata, 'komerce.order_no'));
        $this->assertNotNull(data_get($shipment->metadata, 'komerce.pickup_response'));
        $this->assertNull(data_get($shipment->metadata, 'komerce.fulfillment_error'));

        $presenter = resolve(OrderShipmentOpsPresenter::class);
        $this->assertFalse($presenter->needsPickup($shipment));
        $this->assertFalse($presenter->canPrintLabel($shipment));
    }

    public function test_delivery_only_order_fulfills_using_komerce_origin_and_komerce_destination(): void
    {
        $this->fakeDeliveryConfig();
        config()->set('komerce.shipping_cost_api_key', '');

        [$order, $shipment] = $this->createShipmentReadyForDelivery();
        $inventory = $shipment->inventory;
        resolve(InventoryOrigins::class)->forget($inventory, 'rajaongkir');
        resolve(InventoryOrigins::class)->put($inventory, 'komerce', '17248');

        $metadata = is_string($order->metadata) ? json_decode($order->metadata, true) : (array) $order->metadata;
        unset($metadata['shipping_address']['rajaongkir_destination_id']);
        $metadata['shipping_address']['destination_id'] = '17601';
        $metadata['shipping_address']['destination_driver'] = 'komerce';
        $order->update(['metadata' => $metadata]);

        Http::fake([
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => ['code' => 201, 'status' => 'success'],
                'data' => ['order_id' => 19689, 'order_no' => 'KOM-DELONLY-1'],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'meta' => ['code' => 201, 'status' => 'success'],
                'data' => [['status' => 'success', 'order_no' => 'KOM-DELONLY-1', 'awb' => 'JNE-DELONLY-1']],
            ]),
            'https://delivery.example.invalid/order/api/v1/orders/detail*' => Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => ['order_no' => 'KOM-DELONLY-1', 'airway_bill' => 'JNE-DELONLY-1', 'last_status' => 'ON_PROCESS'],
            ]),
        ]);

        resolve(CreateRajaOngkirDeliveryForShipment::class, [
            'orderShipmentId' => $shipment->id,
        ])->handle();

        $shipment->refresh();
        $this->assertSame('JNE-DELONLY-1', $shipment->awb);
        $this->assertSame('KOM-DELONLY-1', data_get($shipment->metadata, 'komerce.order_no'));
        Http::assertSent(static fn (Request $request): bool => str_contains($request->url(), '/orders/store')
            && (int) $request['shipper_destination_id'] === 17248
            && (int) $request['receiver_destination_id'] === 17601);
    }

    public static function costToDeliveryServiceMappingProvider(): array
    {
        return [
            'spx standard to spxstd' => ['spx', 'Shopee Express', 'SPX Standard', 11000, 'SPX', 'SPXSTD'],
            'ide std to idflat' => ['ide', 'ID Express', 'STD', 8900, 'IDEXPRESS', 'IDFLAT'],
            'jne reg to jneflat' => ['jne', 'Jalur Nugraha Ekakurir (JNE)', 'REG', 10900, 'JNE', 'JNEFlat'],
        ];
    }

    #[DataProvider('costToDeliveryServiceMappingProvider')]
    public function test_cost_quoted_shipments_requote_delivery_services_across_mapped_names(
        string $carrierCode,
        string $carrierName,
        string $serviceName,
        int $cost,
        string $expectedShipping,
        string $expectedType,
    ): void {
        $this->fakeDeliveryConfig();

        [$order, $shipment] = $this->createShipmentReadyForDelivery();

        $shipment->inventory->forceFill([
            'latitude' => -6.7320,
            'longitude' => 108.5523,
        ])->save();

        $orderMetadata = is_string($order->metadata) ? json_decode($order->metadata, true) : (array) $order->metadata;
        $orderMetadata['shipping_address']['pin_point'] = '-6.1754,106.8272';
        $order->update(['metadata' => $orderMetadata]);

        $shipment->forceFill([
            'carrier_code' => $carrierCode,
            'carrier_name' => $carrierName,
            'service_code' => $carrierCode.':'.$serviceName,
            'service_name' => $serviceName,
            'cost' => $cost,
            'metadata' => [
                'rate' => [
                    'provider' => 'rajaongkir',
                    'carrier_code' => $carrierCode,
                    'carrier_name' => $carrierName,
                    'service_name' => $serviceName,
                    'amount' => $cost,
                ],
            ],
        ])->save();

        $orderNo = 'KOM-REQUOTE-'.$expectedShipping;
        $awb = 'AWB-REQUOTE-'.$expectedShipping;

        Http::fake([
            'https://delivery.example.invalid/tariff/api/v1/calculate*' => Http::response([
                'meta' => ['message' => 'Success Calculate Shipping', 'code' => 200, 'status' => 'success'],
                'data' => [
                    'calculate_reguler' => [
                        ['shipping_name' => 'SPX', 'service_name' => 'SPXSTD', 'shipping_cost' => 11000, 'shipping_cashback' => 2750, 'service_fee' => 0, 'grandtotal' => 211000],
                        ['shipping_name' => 'IDEXPRESS', 'service_name' => 'IDFLAT', 'shipping_cost' => 8900, 'shipping_cashback' => 0, 'service_fee' => 0, 'grandtotal' => 208900],
                        ['shipping_name' => 'JNE', 'service_name' => 'JNEFlat', 'shipping_cost' => 10900, 'shipping_cashback' => 0, 'service_fee' => 0, 'grandtotal' => 210900],
                    ],
                    'calculate_cargo' => [],
                    'calculate_instant' => [],
                ],
            ]),
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => ['message' => 'Success Create New Order', 'code' => 201, 'status' => 'success'],
                'data' => ['order_id' => 9001, 'order_no' => $orderNo],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'meta' => ['message' => 'Success Request Pickup', 'code' => 201, 'status' => 'success'],
                'data' => [['status' => 'success', 'order_no' => $orderNo, 'awb' => $awb]],
            ]),
            'https://delivery.example.invalid/order/api/v1/orders/print-label*' => Http::response([
                'meta' => ['message' => 'Generate Print Label success', 'code' => 200, 'status' => 'success'],
                'data' => ['path' => '/storage/label-requote.pdf'],
            ]),
        ]);

        resolve(CreateRajaOngkirDeliveryForShipment::class, [
            'orderShipmentId' => $shipment->id,
        ])->handle();

        $shipment->refresh();
        $this->assertSame($awb, $shipment->awb);

        Http::assertSent(static fn (Request $request): bool => str_contains($request->url(), '/orders/store')
            && data_get($request->data(), 'shipping') === $expectedShipping
            && data_get($request->data(), 'shipping_type') === $expectedType);
    }

    public function test_store_order_includes_pinpoints_enforces_bank_transfer_zero_fees_and_upgrades_pickup_vehicle_by_weight(): void
    {
        $this->fakeDeliveryConfig();

        [$order, $shipment] = $this->createShipmentReadyForDelivery();

        $shipment->inventory->forceFill([
            'latitude' => -6.7320,
            'longitude' => 108.5523,
        ])->save();

        $orderMetadata = is_string($order->metadata) ? json_decode($order->metadata, true) : (array) $order->metadata;
        $orderMetadata['shipping_address']['pin_point'] = '-6.1754,106.8272';
        $order->update(['metadata' => $orderMetadata]);

        // Set total weight to 12 kg (2 x 6000g) -> official pickup_order requires Truk for >= 10kg.
        $shipment->lines()->first()->purchasable->forceFill([
            'weight_value' => 6000,
            'weight_unit' => 'g',
        ])->save();

        // Simulate a stale service_fee/cod_value on a BANK TRANSFER tariff row; must be forced to 0.
        $shipmentMeta = is_array($shipment->metadata) ? $shipment->metadata : [];
        $shipmentMeta['rate']['service_fee'] = 2400;
        $shipmentMeta['rate']['cod_value'] = 218000;
        $shipment->forceFill(['metadata' => $shipmentMeta])->save();

        $this->fakeDeliveryHttp([
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => ['message' => 'Success Create New Order', 'code' => 201, 'status' => 'success'],
                'data' => ['order_id' => 9801, 'order_no' => 'KOM-HEAVY-01'],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'meta' => ['message' => 'Success Request Pickup', 'code' => 201, 'status' => 'success'],
                'data' => [['status' => 'success', 'order_no' => 'KOM-HEAVY-01', 'awb' => 'AWB-HEAVY-01']],
            ]),
            'https://delivery.example.invalid/order/api/v1/orders/print-label*' => Http::response([
                'meta' => ['message' => 'Generate Print Label success', 'code' => 200, 'status' => 'success'],
                'data' => ['path' => '/storage/label-heavy.pdf'],
            ]),
        ]);

        resolve(CreateRajaOngkirDeliveryForShipment::class, [
            'orderShipmentId' => $shipment->id,
        ])->handle();

        Http::assertSent(static fn (Request $request): bool => str_contains($request->url(), '/orders/store')
            && data_get($request->data(), 'origin_pin_point') === '-6.732,108.5523'
            && data_get($request->data(), 'destination_pin_point') === '-6.1754,106.8272'
            && data_get($request->data(), 'payment_method') === 'BANK TRANSFER'
            && (int) data_get($request->data(), 'service_fee') === 0
            && (int) data_get($request->data(), 'cod_value') === 0);

        Http::assertSent(static fn (Request $request): bool => str_contains($request->url(), '/pickup/request')
            && data_get($request->data(), 'pickup_vehicle') === 'Truk'
            && data_get($request->data(), 'pickup_time') === '10:00');
    }

    /**
     * D-L1-003. Komerce checks grand_total against the goods the order lines
     * declare plus the shipping cost (sandbox, 2026-12-11: lines 406000 +
     * shipping 11000 accepted only as 417000). A checkout quote made for
     * another goods value (a coupon-discounted cart total) must not leak into
     * Store Order: the order was refused and stayed unbooked on every retry.
     */
    public function test_store_order_grand_total_is_the_order_lines_plus_shipping_whatever_value_the_checkout_quoted(): void
    {
        $this->fakeDeliveryConfig();

        [, $shipment] = $this->createShipmentReadyForDelivery();

        // Quoted at checkout for the cart total after a 10% coupon (90000).
        $metadata = is_array($shipment->metadata) ? $shipment->metadata : [];
        $metadata['rate']['grandtotal'] = 108000;
        $shipment->forceFill(['metadata' => $metadata])->save();

        $this->fakeDeliveryHttp([
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => ['message' => 'Success Create New Order', 'code' => 201, 'status' => 'success'],
                'data' => ['order_id' => 9802, 'order_no' => 'KOM-COUPON-01'],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'meta' => ['message' => 'Success Request Pickup', 'code' => 201, 'status' => 'success'],
                'data' => [['status' => 'success', 'order_no' => 'KOM-COUPON-01', 'awb' => 'AWB-COUPON-01']],
            ]),
        ]);

        resolve(CreateRajaOngkirDeliveryForShipment::class, [
            'orderShipmentId' => $shipment->id,
        ])->handle();

        // Two units at 50000 plus 18000 shipping.
        Http::assertSent(static fn (Request $request): bool => str_contains($request->url(), '/orders/store')
            && (int) data_get($request->data(), 'order_details.0.subtotal') === 100000
            && (int) data_get($request->data(), 'shipping_cost') === 18000
            && (int) data_get($request->data(), 'grand_total') === 118000);
        $this->assertSame('AWB-COUPON-01', $shipment->refresh()->awb);
    }

    public function test_pickup_vehicle_upgrades_motor_to_mobil_for_weight_between_5kg_and_10kg(): void
    {
        $this->fakeDeliveryConfig();
        config()->set('komerce.pickup_vehicle', 'Motor');

        [, $shipment] = $this->createShipmentReadyForDelivery();

        // Set total weight to 6 kg (2 x 3000g) -> > 5 kg & < 10 kg must upgrade Motor to Mobil.
        $shipment->lines()->first()->purchasable->forceFill([
            'weight_value' => 3000,
            'weight_unit' => 'g',
        ])->save();

        $this->fakeDeliveryHttp([
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => ['message' => 'Success Create New Order', 'code' => 201, 'status' => 'success'],
                'data' => ['order_id' => 9802, 'order_no' => 'KOM-MEDIUM-01'],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'meta' => ['message' => 'Success Request Pickup', 'code' => 201, 'status' => 'success'],
                'data' => [['status' => 'success', 'order_no' => 'KOM-MEDIUM-01', 'awb' => 'AWB-MEDIUM-01']],
            ]),
            'https://delivery.example.invalid/order/api/v1/orders/print-label*' => Http::response([
                'meta' => ['message' => 'Generate Print Label success', 'code' => 200, 'status' => 'success'],
                'data' => ['path' => '/storage/label-medium.pdf'],
            ]),
        ]);

        resolve(CreateRajaOngkirDeliveryForShipment::class, [
            'orderShipmentId' => $shipment->id,
        ])->handle();

        Http::assertSent(static fn (Request $request): bool => str_contains($request->url(), '/pickup/request')
            && data_get($request->data(), 'pickup_vehicle') === 'Mobil'
            && data_get($request->data(), 'pickup_time') === '10:00');
    }

    public function test_store_order_resolves_valid_shipping_address_email_and_skips_invalid_address_email(): void
    {
        $this->fakeDeliveryConfig();

        [$order, $shipment] = $this->createShipmentReadyForDelivery();
        $customer = \App\Models\User::factory()->create(['email' => 'customer-real@example.com']);
        $order->forceFill(['customer_id' => $customer->id])->save();

        $meta = is_string($order->metadata) ? json_decode($order->metadata, true) : (array) $order->metadata;
        $meta['shipping_address']['email'] = 'receiver-override@example.com';
        $order->update(['metadata' => $meta]);

        $payload = resolve(KomerceDeliveryFulfillment::class)->storeOrderPayload($shipment->fresh([
            'order.shippingAddress',
            'order.items',
            'order.customer',
            'inventory',
            'lines.purchasable',
        ]));

        $this->assertSame('receiver-override@example.com', $payload['receiver_email']);

        // Invalid email in shipping_address must be skipped in favor of customer email.
        $meta['shipping_address']['email'] = 'not-an-email';
        $order->update(['metadata' => $meta]);

        $fallbackPayload = resolve(KomerceDeliveryFulfillment::class)->storeOrderPayload($shipment->fresh([
            'order.shippingAddress',
            'order.items',
            'order.customer',
            'inventory',
            'lines.purchasable',
        ]));

        $this->assertSame('customer-real@example.com', $fallbackPayload['receiver_email']);
    }

    public function test_delivery_calculate_rates_prefer_local_courier_logo_over_provider_cdn_even_without_carrier_row(): void
    {
        $this->fakeDeliveryConfig();

        $inventory = Inventory::factory()->create([
            'name' => 'Gudang Cirebon',
            'is_default' => true,
            'latitude' => -6.7320,
            'longitude' => 108.5523,
            'shipping_origins' => ['komerce' => '17248', 'rajaongkir' => '17248'],
        ]);

        Http::fake([
            'https://delivery.example.invalid/tariff/api/v1/calculate*' => Http::response([
                'meta' => ['message' => 'Success Calculate Shipping', 'code' => 200, 'status' => 'success'],
                'data' => [
                    'calculate_reguler' => [
                        [
                            'shipping_name' => 'SPX',
                            'service_name' => 'SPXSTD',
                            'shipping_cost' => 11000,
                            'shipping_cashback' => 0,
                            'service_fee' => 0,
                            'grandtotal' => 111000,
                            'etd' => '2-3 day',
                            'is_cod' => true,
                        ],
                    ],
                    'calculate_cargo' => [],
                    'calculate_instant' => [],
                ],
            ]),
        ]);

        // No sh_carriers row for spx: FetchDeliveryRates must still pick local public/images/couriers/spx.png over Komerce CDN.
        $rates = resolve(FetchDeliveryRates::class)->handle(
            [
                'street_address' => 'Jl. Sudirman 1',
                'city' => 'Jakarta Pusat',
                'state' => 'DKI Jakarta',
                'postal_code' => '10110',
                'destination_id' => '17601',
                'destination_driver' => 'komerce',
                'pin_point' => '-6.1754,106.8272',
            ],
            [new \Shopper\Shipping\DataTransferObjects\Package(length: 10, width: 10, height: 10, weight: 1)],
            $inventory->id,
            100000,
        );

        $this->assertNotEmpty($rates);
        $spxRate = collect($rates)->firstWhere('carrier_code', 'spx');
        $this->assertNotNull($spxRate);
        $this->assertStringContainsString('images/couriers/spx.png', (string) $spxRate['carrier_logo']);
        $this->assertStringNotContainsString('storage.googleapis.com', (string) $spxRate['carrier_logo']);
    }

    public function test_cod_order_requotes_delivery_calculate_with_is_cod_true_when_checkout_tariff_has_zero_service_fee(): void
    {
        $this->fakeDeliveryConfig();

        [$order, $shipment] = $this->createShipmentReadyForDelivery();

        $codMethod = \Shopper\Core\Models\PaymentMethod::factory()->create([
            'title' => 'Bayar di tempat (COD)',
            'slug' => 'cod',
            'driver' => 'manual',
            'is_enabled' => true,
            'metadata' => json_encode(['payment_type' => 'cod']),
        ]);
        $order->forceFill([
            'payment_method_id' => $codMethod->id,
            'payment_status' => PaymentStatus::Pending,
            'price_amount' => 115000,
            'metadata' => json_encode([
                'shipping_address' => [
                    'first_name' => 'Rina',
                    'last_name' => 'Pratiwi',
                    'street_address' => 'Jl. Medan Merdeka Barat 10',
                    'city' => 'Jakarta Pusat',
                    'state' => 'DKI Jakarta',
                    'postal_code' => '10110',
                    'phone_number' => '081298765432',
                    'destination_id' => '17601',
                    'destination_driver' => 'komerce',
                    'pin_point' => '-6.1754,106.8272',
                ],
                'payment' => ['payment_type' => 'cod'],
            ]),
        ])->save();

        $shipment->inventory->forceFill([
            'latitude' => -6.7320,
            'longitude' => 108.5523,
        ])->save();

        // Simulate Checkout Step 2 tariff quoted with is_cod=false (service_fee=0).
        $shipment->forceFill([
            'carrier_code' => 'spx',
            'carrier_name' => 'SPX',
            'service_code' => 'spx:SPXSTD',
            'service_name' => 'SPXSTD',
            'cost' => 11000,
            'metadata' => [
                'rate' => [
                    'provider' => 'shipping_delivery',
                    'carrier_code' => 'spx',
                    'shipping_name' => 'SPX',
                    'service_name' => 'SPXSTD',
                    'shipping_cost' => 11000,
                    'shipping_cashback' => 2750,
                    'service_fee' => 0,
                    'grandtotal' => 115000,
                    'is_cod' => true,
                ],
            ],
        ])->save();

        Http::fake([
            'https://delivery.example.invalid/tariff/api/v1/calculate*' => Http::response([
                'meta' => ['message' => 'Success Calculate Shipping', 'code' => 200, 'status' => 'success'],
                'data' => [
                    'calculate_reguler' => [
                        [
                            'shipping_name' => 'SPX',
                            'service_name' => 'SPXSTD',
                            'shipping_cost' => 11000,
                            'shipping_cashback' => 2750,
                            'service_fee' => 3220,
                            'grandtotal' => 115000,
                            'is_cod' => true,
                        ],
                    ],
                    'calculate_cargo' => [],
                    'calculate_instant' => [],
                ],
            ]),
            'https://delivery.example.invalid/order/api/v1/orders/store' => Http::response([
                'meta' => ['message' => 'Success Create New Order', 'code' => 201, 'status' => 'success'],
                'data' => ['order_id' => 9901, 'order_no' => 'KOM-COD-SPX-1'],
            ]),
            'https://delivery.example.invalid/order/api/v1/pickup/request' => Http::response([
                'meta' => ['message' => 'Success Request Pickup', 'code' => 201, 'status' => 'success'],
                'data' => [['status' => 'success', 'order_no' => 'KOM-COD-SPX-1', 'awb' => 'SPX-COD-AWB-1']],
            ]),
            'https://delivery.example.invalid/order/api/v1/orders/print-label*' => Http::response([
                'meta' => ['message' => 'Generate Print Label success', 'code' => 200, 'status' => 'success'],
                'data' => ['path' => '/storage/label-cod.pdf'],
            ]),
        ]);

        resolve(CreateRajaOngkirDeliveryForShipment::class, [
            'orderShipmentId' => $shipment->id,
        ])->handle();

        Http::assertSent(static fn (Request $request): bool => str_contains($request->url(), '/tariff/api/v1/calculate')
            && str_contains($request->url(), 'cod=yes'));

        Http::assertSent(static fn (Request $request): bool => str_contains($request->url(), '/orders/store')
            && data_get($request->data(), 'payment_method') === 'COD'
            && (int) data_get($request->data(), 'service_fee') === 3220
            && (int) data_get($request->data(), 'cod_value') === 115000);

        $this->assertSame('SPX-COD-AWB-1', $shipment->refresh()->awb);
    }

    public function test_shipping_sync_carriers_runs_once_per_provider_family_when_both_rajaongkir_and_komerce_are_configured(): void
    {
        $this->fakeDeliveryConfig();
        config()->set('komerce.shipping_cost_api_key', 'cost-key');
        config()->set('komerce.rajaongkir.cost_base_url', 'https://shipping.example.invalid');

        Inventory::factory()->create([
            'name' => 'Gudang Cirebon',
            'is_default' => true,
            'latitude' => -6.7320,
            'longitude' => 108.5523,
            'shipping_origins' => ['rajaongkir' => '17248', 'komerce' => '17248'],
        ]);

        $deliveryCalculateCalls = 0;

        Http::fake([
            'https://shipping.example.invalid/api/v1/calculate/domestic-cost' => Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [['code' => 'jnt', 'service' => 'EZ', 'cost' => 11000]],
            ]),
            'https://delivery.example.invalid/tariff/api/v1/calculate*' => function () use (&$deliveryCalculateCalls) {
                $deliveryCalculateCalls++;

                return Http::response([
                    'meta' => ['code' => 200, 'status' => 'success'],
                    'data' => [
                        'calculate_reguler' => [
                            ['shipping_name' => 'JNT', 'service_name' => 'EZ', 'shipping_cost' => 11000],
                        ],
                    ],
                ]);
            },
        ]);

        $this->artisan('shipping:sync-carriers', ['--dry-run' => true])
            ->assertSuccessful();

        $this->assertSame(1, $deliveryCalculateCalls, 'Komerce + RajaOngkir share one provider family and must only sync once per run.');
    }
}
