<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier5;

use App\Actions\Orders\CancelOrderWithProviders;
use App\Actions\Orders\RetryOrderPayment;
use App\Payment\Exceptions\PaymentRetryRefused;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Models\PaymentTransaction;
use Tests\Feature\E2E\VendorPackageTier\Support\KomerceHttpFakeBuilder;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;

/**
 * "Pay again" and a cancel (orders:expire-unpaid, staff, customer) must not
 * interleave: otherwise the retry opens a new Komerce charge for an order the
 * cancel has just voided, the customer pays it and the money lands on a
 * cancelled order whose stock was already released (D-L6-01, found by the
 * order payment model in .claude/skills/verify-order-payment-races and
 * replayed on PostgreSQL by scripts/qa/l6/scenarios/L6-08).
 *
 * Each test runs the second actor inside the Komerce HTTP call the first one
 * is waiting on, which is where the two processes overlap in production. The
 * overlap occurs while the first actor waits for the charge status.
 */
final class PaymentRetryCancelRaceTest extends VendorPackageTierTestCase
{
    private const OLD = 'KOMPAY-RACE-OLD';

    private const NEW = 'KOMPAY-RACE-NEW';

    public function test_pay_again_is_refused_while_the_expiry_is_cancelling_the_order(): void
    {
        $retry = null;
        $order = null;

        $this->fakeKomerce(statusOfOld: 'EXPIRED', onStatus: function () use (&$retry, &$order): void {
            // The customer presses "pay again" while orders:expire-unpaid
            // waits for Komerce to answer its status read.
            try {
                resolve(RetryOrderPayment::class)->handle(Order::query()->findOrFail($order->id));
                $retry = 'created';
            } catch (PaymentRetryRefused $e) {
                $retry = 'refused';
            }
        });
        $order = $this->unpaidOrder(expired: true);

        $this->artisan('orders:expire-unpaid')->assertSuccessful();

        $order->refresh();
        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertSame(PaymentStatus::Voided, $order->payment_status);
        $this->assertSame('refused', $retry, 'The retry ran while the order was being cancelled.');
        $this->assertNoChargeWasOpened();
        $this->assertOnlyPublishedPaymentCallsWereMade();
    }

    public function test_pay_again_is_refused_while_a_staff_cancel_reads_the_open_charge(): void
    {
        $retry = null;
        $order = $this->unpaidOrder(expired: false);
        $this->fakeKomerce(statusOfOld: 'PENDING', onStatus: function () use (&$retry, $order): void {
            // The customer presses "pay again" while the staff cancel
            // reconciles the still open VA with Komerce.
            try {
                resolve(RetryOrderPayment::class)->handle(Order::query()->findOrFail($order->id));
                $retry = 'created';
            } catch (PaymentRetryRefused $e) {
                $retry = 'refused';
            }
        });

        resolve(CancelOrderWithProviders::class)->handle($order);

        $order->refresh();
        $this->assertSame('refused', $retry);
        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertSame(PaymentStatus::Voided, $order->payment_status);
        $this->assertSame(TransactionStatus::Failed, $order->paymentTransactions()->sole()->status);
        $this->assertNoChargeWasOpened();
        $this->assertOnlyPublishedPaymentCallsWereMade();
    }

    public function test_the_expiry_leaves_an_order_alone_while_pay_again_is_running(): void
    {
        $order = $this->unpaidOrder(expired: true);
        $this->fakeKomerce(statusOfOld: 'EXPIRED', onStatus: static function (): void {
            // orders:expire-unpaid runs while "pay again" waits for Komerce.
            Artisan::call('orders:expire-unpaid');
        });

        resolve(RetryOrderPayment::class)->handle($order);

        $order->refresh();
        $this->assertSame(OrderStatus::New, $order->status, 'The order the customer is paying again was cancelled meanwhile.');
        $this->assertSame(PaymentStatus::Pending, $order->payment_status);
        $this->assertSame(self::NEW, data_get(json_decode((string) $order->getRawOriginal('metadata'), true), 'komerce.payment_ref'));
        $this->assertDatabaseHas((new PaymentTransaction)->getTable(), [
            'order_id' => $order->id,
            'reference' => self::NEW,
            'status' => TransactionStatus::Pending->value,
        ]);
    }

    public function test_a_staff_cancel_waits_for_pay_again_to_finish(): void
    {
        $order = $this->unpaidOrder(expired: false);
        $cancel = null;
        // Komerce closed the VA before the stored expiry: only a closed charge is replaced.
        $this->fakeKomerce(statusOfOld: 'EXPIRED', onStatus: function () use ($order, &$cancel): void {
            // Staff press "cancel order" while "pay again" waits for Komerce.
            try {
                resolve(CancelOrderWithProviders::class)->handle(Order::query()->findOrFail($order->id));
                $cancel = 'cancelled';
            } catch (RuntimeException) {
                $cancel = 'refused';
            }
        });

        resolve(RetryOrderPayment::class)->handle($order);

        $order->refresh();
        $this->assertSame('refused', $cancel);
        $this->assertSame(OrderStatus::New, $order->status);
        $this->assertSame(self::NEW, data_get(json_decode((string) $order->getRawOriginal('metadata'), true), 'komerce.payment_ref'));
        $this->assertOnlyPublishedPaymentCallsWereMade();
    }

    /**
     * @param  (callable(): void)|null  $onStatus  run once, inside the first status read of the old charge
     */
    private function fakeKomerce(string $statusOfOld, ?callable $onStatus = null): void
    {
        $base = KomerceHttpFakeBuilder::PAYMENT_BASE.'/api/v1/user/payment';

        $this->applyTier('starter')
            ->withPaymentCreate(['payment_id' => self::NEW, 'virtual_account_number' => '8808001111111111', 'bank_code' => 'BCA', 'amount' => 112000])
            ->withRoute($base.'/status/'.self::OLD, static function () use ($statusOfOld, &$onStatus) {
                if ($onStatus !== null) {
                    $run = $onStatus;
                    $onStatus = null;
                    $run();
                }

                return Http::response(['success' => true, 'data' => [
                    'payment_id' => self::OLD,
                    'status' => $statusOfOld,
                    'amount' => 112000,
                ]]);
            })
            ->apply();
    }

    private function unpaidOrder(bool $expired): Order
    {
        $expiry = $expired ? now()->subMinutes(5) : now()->addHour();

        return $this->fixtures->createOrderWithShipment(
            $this->fixtures->createVerifiedCustomer(),
            [
                'status' => OrderStatus::New,
                'payment_status' => PaymentStatus::Pending,
                'price_amount' => 112000,
                'metadata' => ['komerce' => ['payment_ref' => self::OLD, 'expiry_date' => $expiry->toDateTimeString()]],
            ],
            [],
            ['amount' => 112000, 'reference' => self::OLD, 'metadata' => ['komerce_payment_ref' => self::OLD, 'expiry_date' => $expiry->toDateTimeString()]],
        )['order'];
    }

    private function assertNoChargeWasOpened(): void
    {
        Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/user/payment/create'));
    }

    private function assertOnlyPublishedPaymentCallsWereMade(): void
    {
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/user/payment/')
            && ! ($request->method() === 'GET' && str_contains($request->url(), '/user/payment/status/'))
            && ! ($request->method() === 'POST' && str_ends_with($request->url(), '/user/payment/create')));
    }
}
