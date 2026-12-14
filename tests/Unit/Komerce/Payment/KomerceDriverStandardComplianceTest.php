<?php

declare(strict_types=1);

namespace Tests\Unit\Komerce\Payment;

use App\Integrations\Komerce\Payment\KomerceDriver;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Payment\Facades\Payment;
use Tests\TestCase;

final class KomerceDriverStandardComplianceTest extends TestCase
{
    use RefreshDatabase;

    private function configurePaymentApi(): void
    {
        config()->set('komerce.enabled', true);
        config()->set('komerce.payment_api_key', 'sandbox-payment-key');
        config()->set('komerce.payment_base_url', 'https://payment.example.invalid/user');
        config()->set('komerce.qrisly_api_key', '');
        config()->set('komerce.qrisly_qris_id', '');
        config()->set('komerce.webhook_secret', 'webhook-secret');
        config()->set('shopper.payment.drivers.komerce.enabled', true);
    }

    private function createOrderForAmount(int $amount, ?string $number = null, string $phone = '+62 812-3456-7890'): Order
    {
        $method = PaymentMethod::factory()->create(['driver' => 'komerce', 'is_enabled' => true]);
        $customer = User::factory()->create([
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
            'email' => 'budi-'.uniqid().'@example.com',
            'phone_number' => $phone,
        ]);

        $order = Order::factory()->create([
            'number' => $number ?? 'ORD-STD-'.uniqid(),
            'price_amount' => $amount,
            'currency_code' => 'IDR',
            'payment_method_id' => $method->id,
            'customer_id' => $customer->id,
            'payment_status' => PaymentStatus::Pending,
            'status' => OrderStatus::New,
        ]);

        OrderItem::factory()->create([
            'order_id' => $order->id,
            'name' => 'Test Product',
            'quantity' => 1,
            'unit_price_amount' => $amount,
        ]);

        return $order;
    }

    public function test_create_va_uppercases_channel_normalizes_phone_and_caps_order_id_at_100_chars(): void
    {
        $this->configurePaymentApi();
        $order = $this->createOrderForAmount(25000, 'ORD-STD-LONG', '+62 (812) 3456-7890');
        // sh_orders.number is varchar(32) in PostgreSQL; assign an overlong value
        // in memory to exercise KomerceDriver's 100-character order_id cap.
        $order->number = 'ORD-'.str_repeat('X', 120);

        Http::fake([
            'https://payment.example.invalid/user/api/v1/user/payment/create' => Http::response([
                'meta' => ['message' => 'success create payment', 'code' => 200, 'status' => 'success'],
                'data' => [
                    'payment_id' => 'KPAY-VA-1',
                    'va_number' => '1575350108725935',
                    'bank_code' => 'BCA',
                    'amount' => 25000,
                    'status' => 'PENDING',
                    'expired_at' => '2026-12-12T10:00:00+07:00',
                ],
            ], 200),
        ]);

        $result = Payment::driver(KomerceDriver::CODE)->initiatePayment(25000, 'IDR', [
            'order' => $order,
            'payment_type' => 'bank_transfer',
            'channel_code' => ' bca ',
        ]);

        $this->assertTrue($result->success);
        $this->assertSame('KPAY-VA-1', $result->reference);

        Http::assertSent(static function (Request $request): bool {
            $data = $request->data();

            return str_contains($request->url(), '/api/v1/user/payment/create')
                && ($data['payment_type'] ?? null) === 'bank_transfer'
                && ($data['channel_code'] ?? null) === 'BCA'
                && ($data['customer']['phone'] ?? null) === '6281234567890'
                && strlen((string) ($data['order_id'] ?? '')) === 100
                && ($data['expiry_duration'] ?? 0) >= 3600;
        });
    }

    public function test_create_qris_accepts_5000_omits_channel_and_expiry_and_rejects_below_1000(): void
    {
        $this->configurePaymentApi();
        $order5k = $this->createOrderForAmount(5000);

        Http::fake([
            'https://payment.example.invalid/user/api/v1/user/payment/create' => Http::response([
                'meta' => ['message' => 'success create payment', 'code' => 200, 'status' => 'success'],
                'data' => [
                    'payment_id' => 'KPAY-QRIS-5K',
                    'qr_string' => '000201010212-QRIS-5K',
                    'amount' => 5000,
                    'status' => 'PENDING',
                    'expired_at' => '2026-12-11T05:05:00+07:00',
                ],
            ], 200),
        ]);

        $result = Payment::driver(KomerceDriver::CODE)->initiatePayment(5000, 'IDR', [
            'order' => $order5k,
            'payment_type' => 'qris',
            'channel_code' => 'BCA',
        ]);

        $this->assertTrue($result->success);
        $this->assertSame('KPAY-QRIS-5K', $result->reference);

        Http::assertSent(static function (Request $request): bool {
            $data = $request->data();

            return str_contains($request->url(), '/api/v1/user/payment/create')
                && ($data['payment_type'] ?? null) === 'qris'
                && ! array_key_exists('channel_code', $data)
                && ! array_key_exists('expiry_duration', $data)
                && ($data['amount'] ?? null) === 5000;
        });

        $order500 = $this->createOrderForAmount(500);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Rp1,000');

        Payment::driver(KomerceDriver::CODE)->initiatePayment(500, 'IDR', [
            'order' => $order500,
            'payment_type' => 'qris',
        ]);
    }

    public function test_retrieve_payment_maps_all_komerce_status_values(): void
    {
        $this->configurePaymentApi();

        $cases = [
            'PAID' => 'captured',
            'PENDING' => 'pending',
            'UNPAID' => 'pending',
            'EXPIRED' => 'failed',
            'FAILED' => 'failed',
            'CANCELED' => 'canceled',
            'CANCELLED' => 'canceled',
        ];

        $responses = [];
        foreach (array_keys($cases) as $rawStatus) {
            $paymentId = 'KPAY-ST-'.$rawStatus;
            $responses['https://payment.example.invalid/user/api/v1/user/payment/status/'.$paymentId] = Http::response([
                'meta' => ['message' => 'success get payment', 'code' => 200, 'status' => 'success'],
                'data' => [
                    'payment_id' => $paymentId,
                    'status' => $rawStatus,
                    'amount' => 15000,
                ],
            ], 200);
        }

        Http::fake($responses);

        foreach ($cases as $rawStatus => $expectedStatus) {
            $paymentId = 'KPAY-ST-'.$rawStatus;
            $res = Payment::driver(KomerceDriver::CODE)->retrievePayment($paymentId);
            $this->assertSame($expectedStatus, $res->status, "Status {$rawStatus} should map to {$expectedStatus}");
        }
    }

    public function test_customer_phone_ignores_punctuation_only_profile_phone_and_falls_back_to_shipping_address(): void
    {
        $this->configurePaymentApi();
        $order = $this->createOrderForAmount(25000, 'ORD-PHONE-FB', '---');
        $order->forceFill([
            'metadata' => json_encode([
                'shipping_address' => ['phone_number' => '+62 (813) 9988-7766'],
            ]),
        ])->save();

        Http::fake([
            'https://payment.example.invalid/user/api/v1/user/payment/create' => Http::response([
                'meta' => ['message' => 'success', 'code' => 200, 'status' => 'success'],
                'data' => [
                    'payment_id' => 'KPAY-PHONE-FB',
                    'va_number' => '1575350108725935',
                    'bank_code' => 'BCA',
                    'amount' => 25000,
                    'status' => 'PENDING',
                ],
            ], 200),
        ]);

        Payment::driver(KomerceDriver::CODE)->initiatePayment(25000, 'IDR', [
            'order' => $order,
            'payment_type' => 'bank_transfer',
            'channel_code' => 'BCA',
        ]);

        Http::assertSent(static fn (Request $request): bool => data_get($request->data(), 'customer.phone') === '6281399887766');

        $noPhoneOrder = $this->createOrderForAmount(25000, 'ORD-PHONE-NONE', '( )');
        $noPhoneOrder->forceFill([
            'metadata' => json_encode([
                'shipping_address' => ['phone_number' => '---'],
            ]),
        ])->save();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('customer phone');

        Payment::driver(KomerceDriver::CODE)->initiatePayment(25000, 'IDR', [
            'order' => $noPhoneOrder,
            'payment_type' => 'bank_transfer',
            'channel_code' => 'BCA',
        ]);
    }

    public function test_handle_webhook_maps_paid_expired_failed_and_canceled_statuses(): void
    {
        $this->configurePaymentApi();
        $driver = Payment::driver(KomerceDriver::CODE);
        $secret = 'webhook-secret';

        $cases = [
            'PAID' => 'captured',
            'EXPIRED' => 'failed',
            'FAILED' => 'failed',
            'CANCELED' => 'canceled',
            'CANCELLED' => 'canceled',
        ];

        foreach ($cases as $status => $expectedAction) {
            $raw = json_encode([
                'payment_id' => 'KPAY-WH-'.$status,
                'order_id' => 'ORD-WH-'.$status,
                'status' => $status,
                'amount' => 25000,
            ], JSON_THROW_ON_ERROR);
            $sig = hash_hmac('sha256', $raw, $secret);

            $result = $driver->handleWebhook(
                payload: ['_raw_body' => $raw],
                headers: ['x-callback-api-key' => $sig],
            );

            $this->assertSame($expectedAction, $result->action, "Webhook status {$status} should map to {$expectedAction}");
        }
    }
}
