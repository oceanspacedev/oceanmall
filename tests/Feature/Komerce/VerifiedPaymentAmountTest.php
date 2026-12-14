<?php

declare(strict_types=1);

namespace Tests\Feature\Komerce;

use App\Integrations\Komerce\Actions\Payment\CreateKomercePayment;
use App\Models\PaymentDispute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;
use Tests\Feature\Komerce\Concerns\SignsKomercePaymentCallbacks;
use Tests\TestCase;

final class VerifiedPaymentAmountTest extends TestCase
{
    use RefreshDatabase;
    use SignsKomercePaymentCallbacks;

    private const QRISLY = 'https://qrisly.example.invalid/user/api/v1/qrisly';

    private const PAYMENT = 'https://payment.example.invalid/user/api/v1/user/payment';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'komerce.payment_api_key' => 'test-payment-key',
            'komerce.payment_base_url' => 'https://payment.example.invalid/user',
            'komerce.webhook_secret' => 'webhook-secret',
            'komerce.qrisly_api_key' => 'test-qrisly-key',
            'komerce.qrisly_qris_id' => '18',
            'komerce.qrisly_base_url' => 'https://qrisly.example.invalid/user',
        ]);
    }

    public static function unverifiableAmounts(): iterable
    {
        yield 'missing' => [[]];
        yield 'zero' => [['amount' => 0]];
        yield 'negative' => [['amount' => -1]];
        yield 'fraction' => [['amount' => 10_000.9]];
        yield 'malformed' => [['amount' => '1e4']];
        yield 'requested amount alone' => [['original_amount' => 10_000]];
    }

    #[DataProvider('unverifiableAmounts')]
    public function test_paid_without_a_verified_whole_amount_neither_settles_nor_opens_a_dispute(array $fields): void
    {
        $payment = $this->order();
        $this->attempt($payment, 'KPAY-1', 'payment_api');
        $qrisly = $this->order();
        $this->attempt($qrisly, '1778', 'qrisly');

        Http::fake([
            self::PAYMENT.'/status/KPAY-1' => Http::response(['data' => ['status' => 'PAID', ...$fields]]),
            self::QRISLY.'/payment-status/1778' => Http::response(['data' => ['payment_status' => 'paid', ...$fields]]),
        ]);

        $this->postSignedKomercePaymentWebhook(['payment_id' => 'KPAY-1', 'status' => 'PAID', 'amount' => 10_000])
            ->assertStatus(503)->assertJsonPath('status', 'lookup_failed');
        $this->postJson('/webhooks/komerce/qrisly', ['event' => 'payment.success', 'data' => ['qris_history_id' => 1778, 'status' => 'paid', 'amount' => 10_000]])
            ->assertStatus(503)->assertJsonPath('status', 'lookup_failed');

        Http::assertSentCount(2);
        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->payment_status);
        $this->assertSame(PaymentStatus::Pending, $qrisly->refresh()->payment_status);
        $this->assertSame(0, PaymentDispute::query()->count());
        $this->assertSame(0, PaymentTransaction::query()->where('type', TransactionType::Capture)->count());
    }

    public function test_legacy_amounts_only_apply_when_the_official_field_is_absent(): void
    {
        $payment = $this->order();
        $this->attempt($payment, 'KPAY-1', 'payment_api');
        $qr = $this->order();
        $this->attempt($qr, '1778', 'qrisly');
        $invalid = $this->order();
        $this->attempt($invalid, '1779', 'qrisly');
        Http::fake([
            self::PAYMENT.'/status/KPAY-1' => Http::response(['data' => ['status' => 'PAID'], 'amount' => 10_000]),
            self::QRISLY.'/payment-status/1778' => Http::response(['data' => ['payment_status' => 'paid'], 'paid_amount' => 10_000]),
            self::QRISLY.'/payment-status/1779' => Http::response(['data' => ['payment_status' => 'paid', 'amount' => null, 'final_amount' => 10_000]]),
        ]);

        $this->postSignedKomercePaymentWebhook(['payment_id' => 'KPAY-1', 'status' => 'PAID'])->assertOk();
        $this->postJson('/webhooks/komerce/qrisly', ['event' => 'payment.success', 'data' => ['qris_history_id' => 1778]])->assertOk();
        $this->postJson('/webhooks/komerce/qrisly', ['event' => 'payment.success', 'data' => ['qris_history_id' => 1779]])->assertStatus(503);

        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->payment_status);
        $this->assertSame(PaymentStatus::Paid, $qr->refresh()->payment_status);
        $this->assertSame(PaymentStatus::Pending, $invalid->refresh()->payment_status);
    }

    public static function qrAmounts(): iterable
    {
        yield 'legacy underpayment' => [null, 9_999, false];
        yield 'legacy suffix' => [null, 10_999, true];
        yield 'legacy suffix too large' => [null, 11_000, false];
        yield 'verified amount for the original QR' => [10_003, 10_003, true];
        yield 'different QR suffix' => [10_003, 10_004, false];
        yield 'missing QR suffix' => [10_003, 10_000, false];
        yield 'no unique amount requested' => [10_000, 10_001, false];
    }

    #[DataProvider('qrAmounts')]
    public function test_qrisly_uses_the_amount_of_the_attempt_named_by_the_webhook(?int $final, int $paid, bool $matches): void
    {
        $order = $this->order();
        Http::fake([
            self::QRISLY.'/generate-qris' => Http::response(['success' => true, 'data' => [
                'history_id' => 1778, 'qris_string' => 'QR', 'original_amount' => 10_000, 'final_amount' => $final,
            ]]),
            self::QRISLY.'/payment-status/1778' => Http::response(['meta' => ['status' => 'success', 'code' => 200], 'data' => [
                'history_id' => 1778, 'payment_status' => 'paid', 'amount' => $paid,
            ]]),
        ]);

        if ($final === null) {
            $this->attempt($order, '1778', 'qrisly');
        } else {
            config(['komerce.qrisly_unique_amount' => $final !== 10_000]);
            resolve(CreateKomercePayment::class)->handle($order, ['payment_type' => 'qris']);
        }

        // A new QR is on the order, but the first one is still payable.
        $order->forceFill(['metadata' => json_encode(['komerce' => ['payment_ref' => '1779', 'payment_instructions' => ['payment_id' => '1779', 'amount' => 10_004]]])])->save();

        $this->postJson('/webhooks/komerce/qrisly', ['event' => 'payment.success', 'data' => ['qris_history_id' => '1778', 'status' => 'paid']])
            ->assertOk()->assertJsonPath('success', true);

        $this->assertSame($matches ? PaymentStatus::Paid : PaymentStatus::Pending, $order->refresh()->payment_status);
        if ($matches) {
            $this->assertSame(TransactionType::Capture, PaymentTransaction::query()->where('reference', '1778')->sole()->type);
            $this->assertSame(0, PaymentDispute::query()->count());
        } else {
            $dispute = PaymentDispute::query()->sole();
            $this->assertSame(PaymentDispute::TYPE_AMOUNT_MISMATCH, $dispute->type);
            $this->assertSame($paid, $dispute->amount);
            $this->assertSame($final ?? 10_000, $dispute->expected_amount);
        }
    }

    public function test_payment_aliases_must_come_from_the_signed_body(): void
    {
        $order = $this->order();
        $this->attempt($order, 'KPAY-1', 'payment_api');
        Http::fake([self::PAYMENT.'/status/KPAY-1' => Http::response(['data' => ['status' => 'PAID', 'amount' => '10000']])]);

        $body = '{"status":"PAID"}';
        $this->call('POST', '/webhooks/komerce/payment?payment_id=KPAY-1', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CALLBACK_API_KEY' => hash_hmac('sha256', $body, 'webhook-secret'),
        ], $body)->assertOk();
        Http::assertNothingSent();
        $this->assertSame(PaymentStatus::Pending, $order->refresh()->payment_status);

        $this->postSignedKomercePaymentWebhook(['payment_reference' => 'KPAY-1', 'payment_status' => 'PAID'])->assertOk();
        Http::assertSentCount(1);
        $this->assertSame(PaymentStatus::Paid, $order->refresh()->payment_status);
    }

    private function order(): Order
    {
        return Order::factory()->create([
            'price_amount' => 10_000, 'currency_code' => 'IDR', 'status' => OrderStatus::New, 'payment_status' => PaymentStatus::Pending,
        ]);
    }

    private function attempt(Order $order, string $reference, string $provider): void
    {
        PaymentTransaction::query()->create([
            'order_id' => $order->id, 'driver' => 'komerce', 'reference' => $reference,
            'type' => TransactionType::Initiate, 'status' => TransactionStatus::Pending,
            'amount' => 10_000, 'currency_code' => 'IDR', 'metadata' => ['komerce_provider' => $provider],
        ]);
    }
}
