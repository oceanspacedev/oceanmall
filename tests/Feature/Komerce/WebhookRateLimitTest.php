<?php

declare(strict_types=1);

namespace Tests\Feature\Komerce;

use App\Models\OrderShipment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;
use Tests\Feature\Komerce\Concerns\SignsKomercePaymentCallbacks;
use Tests\TestCase;

/**
 * Each Komerce webhook has its own budget per sender address, and calls that
 * cannot be verified never spend the budget of Komerce's own.
 */
final class WebhookRateLimitTest extends TestCase
{
    use RefreshDatabase;
    use SignsKomercePaymentCallbacks;

    private const PAID = ['payment_id' => 'KOMPAY-1001', 'order_id' => 'ORDER-1001', 'status' => 'PAID', 'amount' => 100000];

    public function test_a_burst_on_one_webhook_never_throttles_the_others(): void
    {
        config(['komerce.webhook_per_minute' => 3]);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->assertNotSame(429, $this->postJson(route('webhooks.komerce.delivery'), [])->status());
        }
        $this->postJson(route('webhooks.komerce.delivery'), [])->assertTooManyRequests();

        $this->assertNotSame(429, $this->postJson(route('webhooks.komerce.payment'), [])->status());
        $this->assertNotSame(429, $this->postJson(route('webhooks.komerce.qrisly'), [])->status());
    }

    public function test_storefront_traffic_from_the_same_address_does_not_spend_the_webhook_budget(): void
    {
        for ($attempt = 1; $attempt <= 61; $attempt++) {
            $this->get(route('shop.search', ['q' => 'kopi']));
        }

        $this->assertNotSame(429, $this->postJson(route('webhooks.komerce.payment'), [])->status());
    }

    public function test_the_default_budget_takes_a_provider_burst(): void
    {
        $this->assertSame(600, config('komerce.webhook_per_minute'));
    }

    public function test_forged_payment_callbacks_never_spend_the_budget_of_signed_ones(): void
    {
        config(['komerce.webhook_per_minute' => 3]);
        $order = $this->unpaidOrder();

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->postSignedKomercePaymentWebhook(self::PAID, overrideSignature: 'forged')->assertUnauthorized();
        }
        $this->postSignedKomercePaymentWebhook(self::PAID, overrideSignature: 'forged')->assertTooManyRequests();

        $this->postSignedKomercePaymentWebhook(self::PAID)->assertOk()->assertJson(['status' => 'handled']);
        $this->assertSame(PaymentStatus::Paid, $order->refresh()->payment_status);
    }

    public function test_signed_payment_callbacks_are_still_capped(): void
    {
        config(['komerce.webhook_per_minute' => 2]);
        $this->unpaidOrder();
        $pending = [...self::PAID, 'status' => 'PENDING'];

        $this->postSignedKomercePaymentWebhook($pending)->assertOk();
        $this->postSignedKomercePaymentWebhook($pending)->assertOk();
        $this->postSignedKomercePaymentWebhook($pending)->assertTooManyRequests();
    }

    public function test_a_wrong_signature_an_empty_secret_or_a_repeated_header_counts_as_unverified(): void
    {
        config(['komerce.webhook_per_minute' => 3]);
        $order = $this->unpaidOrder();
        $body = json_encode(self::PAID, JSON_THROW_ON_ERROR);

        $this->postSignedKomercePaymentWebhook(self::PAID, secret: 'another-secret')->assertUnauthorized();
        $this->postJson('/webhooks/komerce/payment', self::PAID, ['X-Callback-Api-Key' => ['forged', hash_hmac('sha256', $body, 'webhook-secret')]])
            ->assertUnauthorized();
        config(['komerce.webhook_secret' => '']);
        $this->postSignedKomercePaymentWebhook(self::PAID, secret: '')->assertUnauthorized();

        $this->postSignedKomercePaymentWebhook(self::PAID, overrideSignature: 'forged')->assertTooManyRequests();

        config(['komerce.webhook_secret' => 'webhook-secret']);
        $this->postSignedKomercePaymentWebhook(self::PAID)->assertOk();
        $this->assertSame(PaymentStatus::Paid, $order->refresh()->payment_status);
    }

    public function test_delivery_calls_for_one_known_order_spend_neither_another_orders_budget_nor_the_unknown_one(): void
    {
        config(['komerce.webhook_per_minute' => 2]);
        $this->shipment('komerce', 'RO-ORDER-1');
        $this->shipment('rajaongkir', 'RO-ORDER-2');
        $this->shipment('biteship', 'BS-ORDER-1');
        $delivery = fn (mixed $orderNo) => $this->postJson(route('webhooks.komerce.delivery'), ['order_no' => $orderNo, 'status' => 'Dikirim']);

        $delivery('NOT-OURS')->assertOk();
        $delivery('NOT-OURS')->assertOk();
        $delivery('NOT-OURS')->assertTooManyRequests();
        // Another provider's parcel and a malformed number are no Komerce record either.
        $delivery('BS-ORDER-1')->assertTooManyRequests();
        $delivery(['RO-ORDER-1'])->assertTooManyRequests();

        config(['komerce.webhook_per_minute' => 12]);
        for ($call = 1; $call <= 9; $call++) {
            $delivery('RO-ORDER-1')->assertOk();
        }
        $delivery(' RO-ORDER-1 ')->assertOk();
        $delivery('RO-ORDER-1')->assertTooManyRequests();
        // Another order goes on, until all known orders together reach the webhook's budget.
        $delivery('RO-ORDER-2')->assertOk();
        $delivery('RO-ORDER-2')->assertOk();
        $delivery('RO-ORDER-2')->assertTooManyRequests();
    }

    public function test_qrisly_calls_for_one_known_payment_spend_neither_another_payments_budget_nor_the_unknown_one(): void
    {
        config(['komerce.webhook_per_minute' => 2]);
        $this->qrisPayment('komerce', '9001');
        $this->qrisPayment('komerce', '9002');
        $this->qrisPayment('midtrans', '9003');
        $qrisly = fn (array $data) => $this->postJson(route('webhooks.komerce.qrisly'), ['event' => 'payment.success', 'data' => $data]);

        $qrisly(['history_id' => '1'])->assertOk();
        $qrisly(['history_id' => '1'])->assertOk();
        $qrisly(['history_id' => '1'])->assertTooManyRequests();
        $qrisly(['history_id' => '9003'])->assertTooManyRequests();
        $qrisly(['history_id' => ['9001']])->assertTooManyRequests();

        config(['komerce.webhook_per_minute' => 12]);
        // Every field the controller reads the id from names the same payment.
        for ($call = 1; $call <= 5; $call++) {
            $qrisly(['history_id' => 9001])->assertOk();
            $qrisly(['qris_history_id' => '9001'])->assertOk();
        }
        $qrisly(['history_id' => '9001'])->assertTooManyRequests();
        $qrisly(['qris_history_id' => '9002'])->assertOk();
        $qrisly(['qris_history_id' => '9002'])->assertOk();
        $qrisly(['qris_history_id' => '9002'])->assertTooManyRequests();
    }

    private function unpaidOrder(): Order
    {
        config([
            'komerce.webhook_secret' => 'webhook-secret',
            'komerce.payment_api_key' => 'test-komerce-key',
            'komerce.payment_base_url' => 'https://payment.example.invalid/user',
        ]);

        $order = Order::factory()->create([
            'number' => 'ORDER-1001',
            'price_amount' => 100000,
            'currency_code' => 'IDR',
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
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
                'data' => ['payment_id' => 'KOMPAY-1001', 'status' => 'PAID', 'amount' => 100000],
            ]),
        ]);

        return $order;
    }

    private function shipment(string $driver, string $orderNo): void
    {
        OrderShipment::query()->create([
            'order_id' => Order::factory()->create()->id,
            'inventory_id' => Inventory::factory()->create()->id,
            'carrier_code' => 'jne',
            'carrier_name' => 'JNE',
            'service_code' => 'REG',
            'status' => 'labeled',
            'driver' => $driver,
            'external_reference' => $orderNo,
        ]);
    }

    private function qrisPayment(string $driver, string $historyId): void
    {
        PaymentTransaction::query()->create([
            'order_id' => Order::factory()->create()->id,
            'driver' => $driver,
            'type' => TransactionType::Initiate,
            'status' => TransactionStatus::Pending,
            'amount' => 10000,
            'currency_code' => 'IDR',
            'reference' => $historyId,
        ]);
    }

    /** PostgreSQL refuses such text in a query: the call is still counted. */
    public function test_a_number_no_record_can_have_counts_as_unverified(): void
    {
        config(['komerce.webhook_per_minute' => 4]);

        foreach (['delivery' => 'order_no', 'qrisly' => 'history_id'] as $webhook => $field) {
            foreach (["KOM\xFF1", "KOM\0001", 'KÓM1', str_repeat('K', 5000)] as $number) {
                $this->assertNotContains($this->post(route('webhooks.komerce.'.$webhook), [$field => $number])->status(), [429, 500]);
            }

            $this->post(route('webhooks.komerce.'.$webhook), [$field => "KOM\xFF1"])->assertTooManyRequests();
        }
    }
}
