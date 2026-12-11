<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier5;

use App\Actions\Orders\MarkOrderPaid;
use App\Actions\Orders\RecordOrderRefund;
use App\Models\PaymentDispute;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Events\Orders\OrderPaid;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Models\PaymentTransaction;
use Tests\Feature\E2E\VendorPackageTier\Support\KomerceHttpFakeBuilder;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;

/**
 * QRISLY has no cancel endpoint, so after "pay again" the old QR stays
 * payable and a customer can pay both. Komerce stops calling back once it
 * gets 200, so a paid QR that does not settle the order must leave a
 * double-payment dispute, or nobody ever refunds it (D-L6-02, found by the
 * order payment model in .claude/skills/verify-order-payment-races and
 * replayed on PostgreSQL by scripts/qa/l6/scenarios/L6-09).
 */
final class LostCaptureDisputeTest extends VendorPackageTierTestCase
{
    public function test_a_paid_qr_that_reaches_the_order_lock_after_another_capture_becomes_a_double_payment(): void
    {
        $order = null;
        $this->fakeQrislyStatus(onFirstReadOfNewQr: static function () use (&$order): void {
            // While the callback for the new QR reads its status back, the
            // old QR (paid too) is captured by another process.
            resolve(MarkOrderPaid::class)->handle($order, 'komerce', '9001', 50001, 999);
        });
        $order = $this->qrOrderAfterPayAgain();

        $this->postQrislyWebhook(['event' => 'payment.success', 'data' => ['history_id' => '9002', 'status' => 'paid']])
            ->assertOk();

        $order->refresh();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertCaptured($order, '9001');
        $this->assertDoublePayment($order, '9002');
    }

    public function test_a_paid_qr_of_a_paid_order_that_staff_cancelled_becomes_a_double_payment(): void
    {
        $this->fakeQrislyStatus();
        $order = $this->qrOrderAfterPayAgain();
        resolve(MarkOrderPaid::class)->handle($order, 'komerce', '9001', 50001, 999);
        $order->refresh()->forceFill(['status' => OrderStatus::Cancelled, 'cancelled_at' => now()])->save();

        $this->postQrislyWebhook(['event' => 'payment.success', 'data' => ['history_id' => '9002', 'status' => 'paid']])
            ->assertOk();

        $this->assertDoublePayment($order, '9002');
    }

    public function test_a_paid_qr_of_a_partially_refunded_order_never_marks_it_paid_again(): void
    {
        Event::fake([OrderPaid::class]);
        $this->fakeQrislyStatus();
        $order = $this->qrOrderAfterPayAgain();
        resolve(MarkOrderPaid::class)->handle($order, 'komerce', '9001', 50001, 999);
        $order->refresh()->forceFill(['payment_status' => PaymentStatus::PartiallyRefunded])->save();

        $this->postQrislyWebhook(['event' => 'payment.success', 'data' => ['history_id' => '9002', 'status' => 'paid']])
            ->assertOk();

        $this->assertSame(PaymentStatus::PartiallyRefunded, $order->refresh()->payment_status);
        Event::assertDispatchedTimes(OrderPaid::class, 1);
        $this->assertDoublePayment($order, '9002');
    }

    public function test_a_repeated_callback_of_the_capture_itself_raises_nothing(): void
    {
        $this->fakeQrislyStatus();
        $order = $this->qrOrderAfterPayAgain();
        resolve(MarkOrderPaid::class)->handle($order, 'komerce', '9002', 50001, 999);
        $order->refresh()->forceFill(['status' => OrderStatus::Cancelled, 'cancelled_at' => now()])->save();

        $this->postQrislyWebhook(['event' => 'payment.success', 'data' => ['history_id' => '9002', 'status' => 'paid']])
            ->assertOk();

        $this->assertSame(0, PaymentDispute::query()->where('order_id', $order->id)->count());
    }

    public function test_duplicate_of_a_charge_refunded_during_readback_is_not_a_late_payment(): void
    {
        $order = null;
        $admin = $this->fixtures->createAdmin();
        $this->fakeQrislyStatus(onFirstReadOfNewQr: static function () use (&$order, $admin): void {
            resolve(MarkOrderPaid::class)->handle($order, 'komerce', '9002', 50001, 999);
            resolve(RecordOrderRefund::class)->handle($order->refresh(), 50000, 'Paid in error', $admin);
        });
        $order = $this->qrOrderAfterPayAgain();

        $this->postQrislyWebhook(['event' => 'payment.success', 'data' => ['history_id' => '9002']])->assertOk();

        $this->assertSame(PaymentStatus::Refunded, $order->refresh()->payment_status);
        $this->assertSame(0, PaymentDispute::query()->where('order_id', $order->id)->count());
    }

    /**
     * @param  (callable(): void)|null  $onFirstReadOfNewQr
     */
    private function fakeQrislyStatus(?callable $onFirstReadOfNewQr = null): void
    {
        $paid = static fn (string $id) => Http::response(['data' => [
            'history_id' => (int) $id, 'payment_status' => 'paid', 'amount' => 50001, 'final_amount' => 50001,
        ]]);

        $this->applyTier('qrisly_only')
            ->withQrislyStatus('9001', 'paid', 50001)
            ->withRoute(KomerceHttpFakeBuilder::QRISLY_BASE.'/api/v1/qrisly/payment-status/9002', static function () use (&$onFirstReadOfNewQr, $paid) {
                if ($onFirstReadOfNewQr !== null) {
                    $run = $onFirstReadOfNewQr;
                    $onFirstReadOfNewQr = null;
                    $run();
                }

                return $paid('9002');
            })
            ->apply();
    }

    /** An unpaid QRISLY order whose first QR (9001) was replaced by "pay again" (9002). */
    private function qrOrderAfterPayAgain(): Order
    {
        $order = $this->fixtures->createOrderWithShipment(
            $this->fixtures->createVerifiedCustomer(),
            [
                'status' => OrderStatus::New,
                'payment_status' => PaymentStatus::Pending,
                'payment_method_id' => $this->fixtures->paymentMethods['qris']->id,
                'price_amount' => 50000,
                'metadata' => ['komerce' => ['payment_type' => 'qris', 'provider' => 'qrisly', 'payment_ref' => '9002', 'qrisly_history_id' => '9002']],
            ],
            [],
            ['amount' => 50001, 'reference' => '9001', 'status' => TransactionStatus::Failed, 'metadata' => ['komerce_provider' => 'qrisly']],
        )['order'];

        PaymentTransaction::query()->create([
            'order_id' => $order->id, 'driver' => 'komerce', 'type' => 'initiate', 'status' => TransactionStatus::Pending,
            'amount' => 50001, 'currency_code' => 'IDR', 'reference' => '9002', 'metadata' => ['komerce_provider' => 'qrisly'],
        ]);

        return $order;
    }

    public function test_callback_for_another_charge_is_retried_when_its_lookup_fails(): void
    {
        $available = false;
        $this->applyTier('qrisly_only')
            ->withRoute(KomerceHttpFakeBuilder::QRISLY_BASE.'/api/v1/qrisly/payment-status/9002', static function () use (&$available) {
                return $available
                    ? Http::response(['data' => ['history_id' => 9002, 'payment_status' => 'paid', 'final_amount' => 50001]])
                    : Http::response([], 503);
            })->apply();
        $order = $this->qrOrderAfterPayAgain();
        resolve(MarkOrderPaid::class)->handle($order, 'komerce', '9001', 50001, 999);
        $callback = ['event' => 'payment.success', 'data' => ['history_id' => '9002']];

        $this->postQrislyWebhook($callback)->assertStatus(503);
        $this->assertSame(0, PaymentDispute::query()->where('order_id', $order->id)->count());
        $available = true;
        $this->postQrislyWebhook($callback)->assertOk();
        $this->assertDoublePayment($order, '9002');
    }

    private function assertCaptured(Order $order, string $reference): void
    {
        $this->assertDatabaseHas((new PaymentTransaction)->getTable(), [
            'order_id' => $order->id, 'reference' => $reference, 'status' => TransactionStatus::Success->value,
        ]);
    }

    private function assertDoublePayment(Order $order, string $reference): void
    {
        $this->assertDatabaseHas((new PaymentDispute)->getTable(), [
            'order_id' => $order->id, 'driver' => 'komerce', 'reference' => $reference, 'type' => PaymentDispute::TYPE_DOUBLE_PAYMENT,
        ]);
    }
}
