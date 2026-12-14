<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier5;

use App\Actions\Orders\MarkOrderPaid;
use App\Actions\Orders\RecordOrderRefund;
use App\Actions\Orders\RetryOrderPayment;
use App\Payment\Exceptions\PaymentRetryRefused;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Models\PaymentTransaction;
use Tests\Feature\E2E\VendorPackageTier\Support\KomerceHttpFakeBuilder;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;

/**
 * With QRISLY the old QR stays payable while "pay again" replaces it. If the
 * customer pays the old QR and staff refund the order while the retry is
 * still talking to Komerce, the retry must not open a new QR for the
 * refunded order (D-L6-03, found by the order payment model in
 * .claude/skills/verify-order-payment-races and replayed on PostgreSQL by
 * scripts/qa/l6/scenarios/L6-10).
 */
final class RetryAfterRefundTest extends VendorPackageTierTestCase
{
    /**
     * @return iterable<string, array{PaymentStatus}>
     */
    public static function refundedMeanwhile(): iterable
    {
        yield 'fully refunded' => [PaymentStatus::Refunded];
        yield 'partially refunded' => [PaymentStatus::PartiallyRefunded];
    }

    #[DataProvider('refundedMeanwhile')]
    public function test_pay_again_opens_no_qr_for_an_order_refunded_while_it_ran(PaymentStatus $refunded): void
    {
        $order = null;
        $this->applyTier('qrisly_only')
            ->withQrislyGenerate(['history_id' => 9002])
            ->withRoute(KomerceHttpFakeBuilder::QRISLY_BASE.'/api/v1/qrisly/payment-status/9001', static function () use (&$order, $refunded) {
                // While the retry reads the old QR the customer pays it, its
                // callback settles the order, and staff refund it; the read
                // still answers "unpaid", which refuses the retry on its own.
                resolve(MarkOrderPaid::class)->handle($order, 'komerce', '9001', 50001, 999);
                $order->refresh()->forceFill(['payment_status' => $refunded])->save();

                return Http::response(['data' => ['history_id' => 9001, 'payment_status' => 'unpaid', 'amount' => 50001]]);
            })
            ->apply();
        $order = $this->qrOrder();

        try {
            resolve(RetryOrderPayment::class)->handle($order);
            $this->fail('The retry opened a new QR for a refunded order.');
        } catch (PaymentRetryRefused) {
        }

        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/qrisly/generate-qris'));
        $this->assertSame($refunded, $order->refresh()->payment_status);
    }

    /**
     * @return iterable<string, array{int|null, PaymentStatus}>
     */
    public static function settledDuringGenerate(): iterable
    {
        yield 'paid' => [null, PaymentStatus::Paid];
        yield 'paid then partially refunded' => [20000, PaymentStatus::PartiallyRefunded];
        yield 'paid then fully refunded' => [50000, PaymentStatus::Refunded];
    }

    #[DataProvider('settledDuringGenerate')]
    public function test_pay_again_keeps_no_qr_generated_while_the_order_was_settled(?int $refund, PaymentStatus $settled): void
    {
        $orderId = null;
        $admin = $this->fixtures->createAdmin();
        $this->applyTier('qrisly_only')
            ->withQrislyStatus(9001, 'expired', 50001)
            ->withRoute(KomerceHttpFakeBuilder::QRISLY_BASE.'/api/v1/qrisly/generate-qris', static function () use (&$orderId, $refund, $admin) {
                // The old QR read "expired" and passed the retry's recheck.
                // While Komerce generates the new QR a late callback of the
                // old one settles the order, and staff may refund it.
                resolve(MarkOrderPaid::class)->handle(Order::query()->findOrFail($orderId), 'komerce', '9001', 50001, 999);

                if ($refund !== null) {
                    resolve(RecordOrderRefund::class)->handle(Order::query()->findOrFail($orderId), $refund, 'Refund', $admin);
                }

                return Http::response(['success' => true, 'data' => [
                    'history_id' => 9002,
                    'qris_string' => '000201010212QRISLY-9002',
                    'final_amount' => 50001,
                    'expiry_time' => '2026-12-31 23:00:00',
                ]]);
            })
            ->apply();
        $order = $this->qrOrder();
        $orderId = $order->id;

        $refused = false;

        try {
            resolve(RetryOrderPayment::class)->handle($order);
        } catch (PaymentRetryRefused) {
            $refused = true;
        }

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/qrisly/generate-qris'));
        $order->refresh();
        $komerce = json_decode((string) $order->getRawOriginal('metadata'), true)['komerce'];
        $this->assertSame($settled, $order->payment_status);
        $this->assertSame('9001', $komerce['payment_ref'], 'The settled order now points at the QR generated meanwhile.');
        $this->assertNotSame('9002', (string) data_get($komerce, 'payment_instructions.payment_id'));
        $this->assertFalse(PaymentTransaction::query()->where('order_id', $order->id)->where('reference', '9002')->exists());
        $this->assertTrue($refused, 'The customer was not refused.');
    }

    private function qrOrder(): Order
    {
        return $this->fixtures->createOrderWithShipment(
            $this->fixtures->createVerifiedCustomer(),
            [
                'status' => OrderStatus::New,
                'payment_status' => PaymentStatus::Pending,
                'payment_method_id' => $this->fixtures->paymentMethods['qris']->id,
                'price_amount' => 50000,
                'metadata' => ['komerce' => ['payment_type' => 'qris', 'provider' => 'qrisly', 'payment_ref' => '9001', 'qrisly_history_id' => '9001']],
            ],
            [],
            ['amount' => 50001, 'reference' => '9001', 'status' => TransactionStatus::Pending, 'metadata' => ['komerce_provider' => 'qrisly']],
        )['order'];
    }
}
