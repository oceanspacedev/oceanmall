<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier5;

use App\Actions\Orders\CancelOrderWithProviders;
use App\Integrations\Komerce\Komerce;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;

/**
 * An order holds one payable Komerce charge at a time, whichever of QRISLY or
 * the Payment API issued it. Every earlier charge is read back at its own
 * sub-provider before "pay again" opens another, and sync, cancel and the
 * webhooks keep finding a charge after the store switched sub-providers.
 */
final class SingleChargeAcrossSubProvidersTest extends VendorPackageTierTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireModules('Komerce');
    }

    public function test_issued_qrisly_qrs_settle_by_webhook_and_sync_and_expire_after_the_qr_id_is_cleared(): void
    {
        $this->applyTier('payment_and_qrisly', ['komerce.qrisly_qris_id' => ''])
            ->withQrislyStatus('9611', 'paid', 50001)
            ->withQrislyStatus('9612', 'paid', 50001)
            ->withQrislyStatus('9613', 'expired', 50001)
            ->apply();
        $this->assertFalse(Komerce::qrislyEnabled(), 'No new QRISLY QR without the QR id.');

        $webhookOrder = $this->qrislyOrder('9611');
        $syncOrder = $this->qrislyOrder('9612');
        $expiringOrder = $this->qrislyOrder('9613', ['expiry_date' => now()->subHour()->toDateTimeString()]);

        $this->postQrislyWebhook(['event' => 'payment.success', 'data' => ['history_id' => '9611', 'status' => 'paid']])
            ->assertOk();
        $this->assertSame(PaymentStatus::Paid, $webhookOrder->fresh()->payment_status);

        $this->apiSyncPayment($syncOrder->customer, $syncOrder->number)->assertOk();
        $this->assertSame(PaymentStatus::Paid, $syncOrder->fresh()->payment_status);

        $this->artisan('orders:expire-unpaid')->assertSuccessful();
        $this->assertSame(OrderStatus::Cancelled, $expiringOrder->fresh()->status);
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/qrisly/payment-status/9613'));
    }

    public function test_the_payment_webhook_reads_the_payment_api_for_a_va_paid_after_the_order_moved_to_qrisly(): void
    {
        $this->applyTier('payment_and_qrisly')
            ->withPaymentStatus('KOMPAY-MOVED-1', 'PAID', 50000)
            ->apply();

        // Placed by VA, then "pay again" moved it to a QRISLY QR.
        $order = $this->qrislyOrder('9621');
        $this->charge($order, 'KOMPAY-MOVED-1', 'payment_api', TransactionStatus::Failed);

        $this->postSignedKomercePaymentWebhook([
            'payment_id' => 'KOMPAY-MOVED-1',
            'order_id' => $order->number,
            'status' => 'PAID',
            'amount' => 50000,
        ])->assertOk();

        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/user/payment/status/KOMPAY-MOVED-1'));
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/qrisly/payment-status/KOMPAY-MOVED-1'));
    }

    public function test_sync_cancel_and_pay_again_each_find_an_earlier_charge_paid_behind_a_newer_one(): void
    {
        $this->applyTier('payment_and_qrisly')
            ->withPaymentStatus('KOMPAY-EARLY-*', 'PAID', 50000)
            ->withQrislyStatus('*', 'expired', 50001)
            ->apply();

        foreach (['sync', 'cancel', 'retry'] as $index => $action) {
            $order = $this->qrislyOrder('963'.$index);
            $this->charge($order, 'KOMPAY-EARLY-'.$index, 'payment_api', TransactionStatus::Failed);

            match ($action) {
                'sync' => $this->apiSyncPayment($order->customer, $order->number)->assertOk(),
                'cancel' => $this->apiCancelOrder($order->customer, $order->number)->assertStatus(422),
                'retry' => $this->apiRetryPayment($order->customer, $order->number)
                    ->assertStatus(422)
                    ->assertJsonPath('message', 'Pesanan ini sudah dibayar. Tarik untuk memperbarui status.'),
            };

            $order->refresh();
            $this->assertSame(PaymentStatus::Paid, $order->payment_status, "{$action} missed the paid earlier charge.");
            $this->assertNotSame(OrderStatus::Cancelled, $order->status);
        }

        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/qrisly/generate-qris')
            || str_contains($request->url(), '/user/payment/create'));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function unreadableStatus(): iterable
    {
        yield '401' => [401];
        yield '403' => [403];
        yield '500' => [500];
        yield '503' => [503];
    }

    #[DataProvider('unreadableStatus')]
    public function test_pay_again_opens_no_charge_while_an_earlier_charge_cannot_be_read(int $status): void
    {
        $this->applyTier('payment_and_qrisly')
            ->withPaymentStatus('KOMPAY-UNREAD-1', 'EXPIRED', 50000)
            ->withQrislyStatus('9641', 'paid', 50001, $status)
            ->apply();

        // The newest charge reads expired; the QR before it does not answer.
        $order = $this->qrislyOrder('9641');
        $this->charge($order, 'KOMPAY-UNREAD-1', 'payment_api', TransactionStatus::Pending);
        $order->forceFill(['metadata' => json_encode(['komerce' => [
            'provider' => 'payment_api',
            'payment_type' => 'qris',
            'payment_ref' => 'KOMPAY-UNREAD-1',
        ]])])->save();

        $this->apiRetryPayment($order->customer, $order->number)->assertStatus(422);
        $this->assertNothingCharged();
        $this->assertSame(
            2,
            PaymentTransaction::query()->where('order_id', $order->id)->where('status', TransactionStatus::Pending)->count(),
        );
    }

    public function test_pay_again_with_the_earlier_sub_provider_key_removed_opens_no_charge(): void
    {
        $this->applyTier('payment_and_qrisly')->apply();
        $order = $this->qrislyOrder('9651');
        config(['komerce.qrisly_api_key' => '', 'komerce.qrisly_qris_id' => '']);

        $this->apiRetryPayment($order->customer, $order->number)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Pembayaran pesanan ini tidak bisa diulang.');
        Http::assertNothingSent();
    }

    public function test_pay_again_opens_one_new_charge_once_every_earlier_charge_reads_expired_or_failed(): void
    {
        $this->applyTier('payment_and_qrisly')
            ->withPaymentStatus('KOMPAY-DONE-1', 'FAILED', 50000)
            ->withQrislyStatus('9661', 'expired', 50001)
            ->withQrislyGenerate(['history_id' => 9662])
            ->apply();

        $order = $this->qrislyOrder('9661');
        $this->charge($order, 'KOMPAY-DONE-1', 'payment_api', TransactionStatus::Pending);

        $this->apiRetryPayment($order->customer, $order->number)
            ->assertOk()
            ->assertJsonPath('data.payment_action.data.provider', 'qrisly')
            ->assertJsonPath('data.payment_action.data.payment_id', '9662');

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/user/payment/status/KOMPAY-DONE-1'));
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/qrisly/payment-status/9661'));
        $this->assertSame(
            ['9662'],
            PaymentTransaction::query()->where('order_id', $order->id)->where('status', TransactionStatus::Pending)->pluck('reference')->all(),
        );
    }

    public function test_cancel_refuses_while_a_charge_whose_key_is_set_cannot_be_read(): void
    {
        $this->applyTier('payment_and_qrisly')
            ->withQrislyStatus('9671', 'paid', 50001, 503)
            ->apply();
        $order = $this->qrislyOrder('9671');

        try {
            resolve(CancelOrderWithProviders::class)->handle($order);
            $this->fail('An order whose QR could not be read was cancelled.');
        } catch (RuntimeException) {
        }

        $this->assertSame(OrderStatus::New, $order->fresh()->status);
    }

    /**
     * @param  array<string, mixed>  $komerce
     */
    private function qrislyOrder(string $historyId, array $komerce = []): Order
    {
        return $this->fixtures->createOrderWithShipment(
            $this->fixtures->createVerifiedCustomer(),
            [
                'status' => OrderStatus::New,
                'payment_status' => PaymentStatus::Pending,
                'payment_method_id' => $this->fixtures->paymentMethods['qris']->id,
                'price_amount' => 50000,
                'metadata' => ['komerce' => array_merge([
                    'payment_type' => 'qris',
                    'provider' => 'qrisly',
                    'payment_ref' => $historyId,
                    'qrisly_history_id' => $historyId,
                ], $komerce)],
            ],
            [],
            ['amount' => 50001, 'reference' => $historyId, 'metadata' => ['komerce_provider' => 'qrisly']],
        )['order'];
    }

    private function charge(Order $order, string $reference, string $provider, TransactionStatus $status): void
    {
        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'payment_method_id' => $order->payment_method_id,
            'driver' => 'komerce',
            'type' => TransactionType::Initiate,
            'status' => $status,
            'amount' => 50000,
            'currency_code' => 'IDR',
            'reference' => $reference,
            'metadata' => ['komerce_provider' => $provider],
        ]);
    }

    private function assertNothingCharged(): void
    {
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/qrisly/generate-qris')
            || str_contains($request->url(), '/user/payment/create'));
    }
}
