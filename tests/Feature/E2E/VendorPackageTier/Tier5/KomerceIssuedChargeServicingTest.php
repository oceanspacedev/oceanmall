<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier5;

use App\Actions\Cpanel\ResolveDisputeWithRefund;
use App\Actions\Orders\CancelOrderWithProviders;
use App\Actions\Orders\RetryOrderPayment;
use App\Actions\Orders\SyncOrderPayment;
use App\Integrations\Komerce\Actions\Payment\CreateKomercePayment;
use App\Integrations\Komerce\Actions\Payment\SyncKomercePaymentStatus;
use App\Models\PaymentDispute;
use App\Models\User;
use App\Payment\Exceptions\PaymentRetryRefused;
use App\Payment\OrderPaymentLock;
use App\Payment\PaymentActions;
use App\Payment\PaymentMethodCatalog;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Facades\Payment;
use Shopper\Payment\Models\PaymentTransaction;
use Tests\Feature\E2E\VendorPackageTier\Support\KomerceHttpFakeBuilder;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;
use Throwable;

/**
 * A Komerce charge already issued is read back and closed at the
 * sub-provider that issued it for as long as a key can read it, whatever the
 * store sells now; money staff already settled never blocks the order; and
 * "pay again" leaves one payable charge however long its reads take.
 */
final class KomerceIssuedChargeServicingTest extends VendorPackageTierTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireModules('Komerce');
    }

    public function test_a_qrisly_only_store_with_the_qr_id_cleared_sells_nothing_but_reads_back_every_qr_it_issued(): void
    {
        $this->applyTier('qrisly_only', ['komerce.qrisly_qris_id' => ''])
            ->withQrislyStatus('9701', 'paid', 50001)
            ->withQrislyStatus('9702', 'paid', 50001)
            ->withQrislyStatus('9703', 'paid', 50001)
            ->withQrislyStatus('9704', 'expired', 50001)
            ->apply();
        $catalog = new PaymentMethodCatalog;
        $this->assertFalse($catalog->driverReady('komerce'), 'No new QR is sold without the QR id.');

        $checked = $this->qrislyOrder('9701');
        $this->assertFalse(resolve(PaymentActions::class)->canRetry($checked), 'Pay again opens nothing.');
        $this->assertSame(SyncOrderPayment::HANDLED, resolve(SyncOrderPayment::class)->handle($checked));
        $this->assertSame(PaymentStatus::Paid, $checked->fresh()->payment_status);

        $staffCancelled = $this->qrislyOrder('9702');
        resolve(CancelOrderWithProviders::class)->handle($staffCancelled);
        $this->assertSame(PaymentStatus::Paid, $staffCancelled->fresh()->payment_status, 'Staff cancel settles a paid QR instead of voiding it.');
        $this->assertNotSame(OrderStatus::Cancelled, $staffCancelled->fresh()->status);

        $paidLongAgo = $this->qrislyOrder('9703', ['expiry_date' => now()->subHours(30)->toDateTimeString()]);
        $expired = $this->qrislyOrder('9704', ['expiry_date' => now()->subHour()->toDateTimeString()]);
        $this->artisan('orders:expire-unpaid')->assertSuccessful();

        $this->assertSame(PaymentStatus::Paid, $paidLongAgo->fresh()->payment_status, 'The expiry read the QR before cancelling.');
        $this->assertSame(OrderStatus::Cancelled, $expired->fresh()->status);
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/qrisly/payment-status/9704'));

        // Closing an issued QR needs only the QRISLY key, also next to a Payment API key.
        config(['komerce.payment_api_key' => 'payment-key']);
        $this->assertTrue(Payment::driver('komerce')->cancelPayment('9704')->success);
    }

    public function test_the_expiry_settles_a_paid_qr_although_an_older_charges_key_is_gone(): void
    {
        $this->applyTier('payment_and_qrisly')
            ->withQrislyStatus('9721', 'paid', 50001)
            ->apply();
        $order = $this->qrislyOrder('9721', ['expiry_date' => now()->subHours(30)->toDateTimeString()]);
        $this->charge($order, 'KOMPAY-OLD-9721', 'payment_api', TransactionStatus::Failed);
        config(['komerce.payment_api_key' => '']);

        $this->artisan('orders:expire-unpaid')->assertSuccessful();

        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
    }

    public function test_an_unpaid_qr_next_to_a_charge_no_key_reads_waits_out_the_local_grace(): void
    {
        $this->applyTier('payment_and_qrisly')
            ->withQrislyStatus('9722', 'expired', 50001)
            ->withQrislyStatus('9723', 'expired', 50001)
            ->apply();
        $recent = $this->qrislyOrder('9722', ['expiry_date' => now()->subHours(2)->toDateTimeString()]);
        $this->charge($recent, 'KOMPAY-OLD-9722', 'payment_api', TransactionStatus::Failed);
        $pastGrace = $this->qrislyOrder('9723', ['expiry_date' => now()->subHours(30)->toDateTimeString()]);
        $this->charge($pastGrace, 'KOMPAY-OLD-9723', 'payment_api', TransactionStatus::Failed);
        config(['komerce.payment_api_key' => '']);

        $this->artisan('orders:expire-unpaid')->assertSuccessful();

        $this->assertSame(OrderStatus::New, $recent->fresh()->status, 'The VA no key reads may have been paid: the order waits.');
        $this->assertSame(OrderStatus::Cancelled, $pastGrace->fresh()->status);
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/qrisly/payment-status/9722'));
    }

    public function test_a_charge_whose_amount_mismatch_staff_refunded_blocks_neither_expiry_cancel_nor_pay_again(): void
    {
        $this->fakeMismatchCharges(['1', '2', '3']);
        $expiring = $this->orderWithRefundedMismatch('1', expired: true);
        $cancelling = $this->orderWithRefundedMismatch('2');
        $retrying = $this->orderWithRefundedMismatch('3');

        $this->artisan('orders:expire-unpaid')->assertSuccessful();
        $this->assertSame(OrderStatus::Cancelled, $expiring->fresh()->status, 'Its stock goes back on sale.');

        $this->apiCancelOrder($cancelling->customer, $cancelling->number)->assertOk();
        $this->assertSame(OrderStatus::Cancelled, $cancelling->fresh()->status);

        $this->apiRetryPayment($retrying->customer, $retrying->number)->assertOk();
        $this->assertSame(PaymentStatus::Pending, $retrying->fresh()->payment_status);
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/user/payment/create'));

        // The refund the dispute booked ("dispute-{id}") is money sent back, never a charge to read.
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), 'dispute-'));
    }

    public function test_an_order_whose_only_charge_had_its_amount_mismatch_refunded_reads_as_not_paid(): void
    {
        $this->fakeMismatchCharges(['4']);
        $order = $this->orderWithRefundedMismatch('4', withRetry: false);

        $this->assertSame('not_paid', resolve(SyncKomercePaymentStatus::class)->reconcile($order, verifyEvenIfUnentitled: true));
        $this->assertSame(OrderStatus::Cancelled, resolve(CancelOrderWithProviders::class)->handle($order)->status);
        Http::assertNothingSent();
    }

    public function test_pay_again_follows_the_driver_the_order_was_placed_with_over_its_methods_new_one(): void
    {
        $this->applyTier('starter');
        $moved = PaymentMethod::factory()->create([
            'title' => 'BCA VA',
            'slug' => 'bca-va-moved',
            'driver' => 'xendit',
            'is_enabled' => true,
            'metadata' => json_encode(['payment_type' => 'bank_transfer', 'channel_code' => 'BCA']),
        ]);
        // Its first payment never got through: only the placing driver is recorded.
        $order = $this->fixtures->createOrderWithShipment(
            $this->fixtures->createVerifiedCustomer(),
            ['status' => OrderStatus::New, 'payment_status' => PaymentStatus::Pending, 'payment_method_id' => $moved->id, 'price_amount' => 50000],
            [],
            null,
        )['order'];
        $order->forceFill(['metadata' => json_encode(['payment' => ['driver' => 'komerce', 'payment_type' => 'bank_transfer', 'channel_code' => 'BCA']])])->save();

        $this->assertTrue(resolve(PaymentActions::class)->canRetry($order));
        $this->assertSame('KOMPAY-VA-1', resolve(RetryOrderPayment::class)->handle($order)['data']['payment_id'] ?? null);
    }

    public function test_pay_again_reports_a_paid_charge_whose_amount_cannot_be_read_as_a_failure_not_as_paid(): void
    {
        $this->applyTier('qrisly_only')
            ->withRoute(KomerceHttpFakeBuilder::QRISLY_BASE.'/api/v1/qrisly/payment-status/9901', Http::response([
                'data' => ['history_id' => 9901, 'payment_status' => 'paid', 'original_amount' => 50000],
            ]))
            ->apply();
        $order = $this->qrislyOrder('9901');

        try {
            resolve(RetryOrderPayment::class)->handle($order);
            $this->fail('Pay again must not replace a paid charge.');
        } catch (PaymentRetryRefused $e) {
            $this->fail("Refused as [{$e->reason}] while the order is still unpaid.");
        } catch (RuntimeException) {
            // A temporary failure: the customer checks again later.
        }

        $this->assertSame(PaymentStatus::Pending, $order->fresh()->payment_status);
        $this->assertNothingCharged();
    }

    /**
     * The customer taps "pay again" a second time while the first tap still
     * reads five earlier charges, each answering near the provider timeout:
     * the locks hold (29 s a read), or they lapse (40 s a read) and the first
     * tap sees the charge the second one opened.
     */
    #[DataProvider('secondsPerRead')]
    public function test_two_pay_again_taps_open_one_charge_however_long_the_reads_take(int $secondsPerRead): void
    {
        $generated = 0;
        $reads = 0;
        $nested = false;
        $order = null;
        $second = null;

        $slowRead = function (array $body) use (&$reads, &$nested, &$second, &$order, $secondsPerRead) {
            if (! $nested) {
                $this->travel($secondsPerRead)->seconds();

                if (++$reads === 5) {
                    $nested = true;
                    $second = $this->tryRetry(Order::query()->findOrFail($order->id));
                    $nested = false;
                }
            }

            return Http::response($body);
        };

        $this->applyTier('payment_and_qrisly', applyHttpFake: false)
            ->withRoute(KomerceHttpFakeBuilder::QRISLY_BASE.'/api/v1/qrisly/payment-status/*', static fn () => $slowRead(['data' => ['history_id' => 9911, 'payment_status' => 'expired', 'amount' => 50001]]))
            ->withRoute(KomerceHttpFakeBuilder::PAYMENT_BASE.'/api/v1/user/payment/status/KOMPAY-*', static fn () => $slowRead(['success' => true, 'data' => ['payment_id' => 'KOMPAY-OLD', 'status' => 'EXPIRED', 'amount' => 50000]]))
            ->withRoute(KomerceHttpFakeBuilder::QRISLY_BASE.'/api/v1/qrisly/generate-qris', static function () use (&$generated) {
                $generated++;

                return Http::response(['success' => true, 'data' => [
                    'history_id' => 9920 + $generated,
                    'qris_string' => '000201010212QRISLY-'.$generated,
                    'final_amount' => 50001,
                    'expiry_time' => now()->addDay()->toDateTimeString(),
                ]]);
            })
            ->apply();

        $order = $this->qrislyOrder('9911');
        foreach (['KOMPAY-OLD-1', 'KOMPAY-OLD-2', 'KOMPAY-OLD-3', 'KOMPAY-OLD-4'] as $reference) {
            $this->charge($order, $reference, 'payment_api', TransactionStatus::Failed);
        }

        $first = $this->tryRetry($order);

        $this->assertSame(1, $generated, 'One payable QR for one order.');
        $this->assertSame(1, collect([$first, $second])->filter(static fn (mixed $outcome): bool => ! $outcome instanceof Throwable)->count());
        $this->assertSame(1, PaymentTransaction::query()->where('order_id', $order->id)->where('status', TransactionStatus::Pending)->count());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function secondsPerRead(): array
    {
        return [
            'the reads stay within the locks' => [29],
            'the reads outlast the locks' => [45],
        ];
    }

    public function test_a_charge_another_pay_again_saved_first_is_the_one_shown(): void
    {
        $order = null;
        $this->applyTier('qrisly_only')
            ->withQrislyStatus('9930', 'expired', 50001)
            ->withRoute(KomerceHttpFakeBuilder::QRISLY_BASE.'/api/v1/qrisly/generate-qris', function () use (&$order) {
                // A second tap saved its charge while this one was being created.
                $this->charge($order, '9931', 'qrisly', TransactionStatus::Pending);

                return Http::response(['success' => true, 'data' => [
                    'history_id' => 9932,
                    'qris_string' => '000201010212QRISLY-LATE',
                    'final_amount' => 50001,
                    'expiry_time' => now()->addDay()->toDateTimeString(),
                ]]);
            })
            ->apply();
        $order = $this->qrislyOrder('9930');

        $this->assertInstanceOf(PaymentRetryRefused::class, $this->tryRetry($order));
        $this->assertFalse(PaymentTransaction::query()->where('order_id', $order->id)->where('reference', '9932')->exists());
        $this->assertNotSame('9932', data_get(json_decode((string) $order->fresh()->getAttribute('metadata'), true), 'komerce.payment_instructions.payment_id'));
    }

    private function tryRetry(Order $order): mixed
    {
        try {
            return resolve(RetryOrderPayment::class)->handle($order);
        } catch (Throwable $e) {
            return $e;
        }
    }

    /**
     * A Rp50.000 order whose first VA was paid Rp40.000: the mismatch was
     * disputed and refunded by staff (ResolveDisputeWithRefund books it as a
     * "dispute-{id}" refund), then the customer paid again with a VA that
     * expired unpaid.
     */
    private function orderWithRefundedMismatch(string $suffix, bool $withRetry = true, bool $expired = false): Order
    {
        $first = 'KOMPAY-MM-A'.$suffix;
        $second = 'KOMPAY-MM-B'.$suffix;
        $current = $withRetry ? $second : $first;
        $order = $this->fixtures->createOrderWithShipment(
            $this->fixtures->createVerifiedCustomer(),
            [
                'status' => OrderStatus::New,
                'payment_status' => PaymentStatus::Pending,
                'payment_method_id' => $this->fixtures->paymentMethods['bca']->id,
                'price_amount' => 50000,
                'metadata' => ['komerce' => [
                    'payment_type' => 'bank_transfer',
                    'channel_code' => 'BCA',
                    'provider' => 'payment_api',
                    'payment_ref' => $current,
                    'expiry_date' => ($expired ? now()->subHours(2) : now()->addHours(2))->toDateTimeString(),
                    'payment_instructions' => ['payment_id' => $current, 'provider' => 'payment_api', 'payment_type' => 'bank_transfer'],
                ]],
            ],
            [],
            ['amount' => 50000, 'reference' => $current, 'metadata' => ['komerce_provider' => 'payment_api']],
        )['order'];

        if ($withRetry) {
            $this->charge($order, $first, 'payment_api', TransactionStatus::Failed);
        }

        $dispute = PaymentDispute::query()->create([
            'order_id' => $order->id,
            'driver' => 'komerce',
            'type' => PaymentDispute::TYPE_AMOUNT_MISMATCH,
            'status' => PaymentDispute::STATUS_OPEN,
            'reference' => $first,
            'amount' => 40000,
            'expected_amount' => 50000,
            'currency_code' => 'IDR',
            'reason' => 'Nominal tidak cocok.',
        ]);
        resolve(ResolveDisputeWithRefund::class)->handle($dispute, User::factory()->create(), null, 'dispute-'.$dispute->id, 'Dikembalikan.');

        return $order->fresh();
    }

    /**
     * Each order's first VA answers paid Rp40.000, its second expired.
     *
     * @param  list<string>  $suffixes
     */
    private function fakeMismatchCharges(array $suffixes): void
    {
        $fake = $this->applyTier('payment_and_qrisly', applyHttpFake: false);
        foreach ($suffixes as $suffix) {
            $fake->withPaymentStatus('KOMPAY-MM-A'.$suffix, 'PAID', 40000)
                ->withPaymentStatus('KOMPAY-MM-B'.$suffix, 'EXPIRED', 50000);
        }
        $fake->apply();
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

    public function test_past_grace_expiry_still_fails_closed_when_a_readable_qrisly_charge_cannot_be_verified(): void
    {
        $this->applyTier('payment_and_qrisly', applyHttpFake: false)
            ->withRoute(KomerceHttpFakeBuilder::QRISLY_BASE.'/api/v1/qrisly/payment-status/9501', Http::response(['message' => 'Internal error'], 500))
            ->withRoute(KomerceHttpFakeBuilder::QRISLY_BASE.'/api/v1/qrisly/payment-status/9502', Http::response([
                'data' => ['history_id' => 9502, 'payment_status' => 'paid'],
            ]))
            ->apply();

        $pastGrace = ['expiry_date' => now()->subHours(30)->toDateTimeString()];
        $serverErrorOrder = $this->qrislyOrder('9501', $pastGrace);
        $this->charge($serverErrorOrder, 'KOMPAY-OLD-9501', 'payment_api', TransactionStatus::Failed);

        $paidNoAmountOrder = $this->qrislyOrder('9502', $pastGrace);
        $this->charge($paidNoAmountOrder, 'KOMPAY-OLD-9502', 'payment_api', TransactionStatus::Failed);

        // Payment API key removed, QRISLY key still active and entitled.
        config()->set('komerce.payment_api_key', '');

        $this->artisan('orders:expire-unpaid')->assertSuccessful();

        $this->assertSame(OrderStatus::New, $serverErrorOrder->fresh()->status);
        $this->assertSame(PaymentStatus::Pending, $serverErrorOrder->fresh()->payment_status);
        $this->assertSame(OrderStatus::New, $paidNoAmountOrder->fresh()->status);
        $this->assertSame(PaymentStatus::Pending, $paidNoAmountOrder->fresh()->payment_status);
    }

    public function test_slow_multi_charge_expiry_holds_order_lock_and_aborts_if_a_fresh_charge_lands_mid_read(): void
    {
        $order = null;
        $reads = 0;
        $retryRefusedDuringRead = false;

        $this->applyTier('payment_and_qrisly', applyHttpFake: false)
            ->withRoute(KomerceHttpFakeBuilder::QRISLY_BASE.'/api/v1/qrisly/payment-status/9601', function () use (&$reads) {
                $this->travel(29)->seconds();
                $reads++;

                return Http::response(['data' => ['history_id' => 9601, 'payment_status' => 'expired', 'amount' => 50001]]);
            })
            ->withRoute(KomerceHttpFakeBuilder::PAYMENT_BASE.'/api/v1/user/payment/status/KOMPAY-SLOW-*', function () use (&$reads, &$order, &$retryRefusedDuringRead) {
                $this->travel(29)->seconds();
                $reads++;

                if ($reads === 5) {
                    try {
                        resolve(RetryOrderPayment::class)->handle(Order::query()->findOrFail($order->id));
                    } catch (PaymentRetryRefused) {
                        $retryRefusedDuringRead = true;
                    }
                }

                return Http::response(['success' => true, 'data' => ['payment_id' => 'KOMPAY-SLOW', 'status' => 'EXPIRED', 'amount' => 50000]]);
            })
            ->withRoute(KomerceHttpFakeBuilder::QRISLY_BASE.'/api/v1/qrisly/generate-qris', Http::response([
                'success' => true,
                'data' => [
                    'history_id' => 9699,
                    'qris_string' => '000201010212QRISLY-SHOULD-NOT-OPEN',
                    'final_amount' => 50001,
                    'expiry_time' => now()->addDay()->toDateTimeString(),
                ],
            ]))
            ->apply();

        $order = $this->qrislyOrder('9601', ['expiry_date' => now()->subHours(2)->toDateTimeString()]);
        foreach (['KOMPAY-SLOW-1', 'KOMPAY-SLOW-2', 'KOMPAY-SLOW-3', 'KOMPAY-SLOW-4'] as $ref) {
            $this->charge($order, $ref, 'payment_api', TransactionStatus::Failed);
        }

        $this->assertGreaterThanOrEqual(210, OrderPaymentLock::secondsFor($order));

        $this->artisan('orders:expire-unpaid')->assertSuccessful();

        $this->assertTrue($retryRefusedDuringRead, 'OrderPaymentLock must outlast 5 x 29s reads.');
        $this->assertNothingCharged();
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);

        // Defense in depth: even if a fresh charge commits during expiry's
        // reads (e.g., cache lock evicted), expiry aborts under the row lock.
        $order2 = null;
        $this->applyTier('qrisly_only', applyHttpFake: false)
            ->withRoute(KomerceHttpFakeBuilder::QRISLY_BASE.'/api/v1/qrisly/payment-status/9602', function () use (&$order2) {
                resolve(CreateKomercePayment::class)->handle(
                    Order::query()->findOrFail($order2->id),
                    ['payment_type' => 'qris'],
                );

                return Http::response(['data' => ['history_id' => 9602, 'payment_status' => 'expired', 'amount' => 50001]]);
            })
            ->withRoute(KomerceHttpFakeBuilder::QRISLY_BASE.'/api/v1/qrisly/generate-qris', Http::response([
                'success' => true,
                'data' => [
                    'history_id' => 9622,
                    'qris_string' => '000201010212QRISLY-LIVE-9622',
                    'final_amount' => 50001,
                    'expiry_time' => now()->addDay()->toDateTimeString(),
                ],
            ]))
            ->apply();

        $order2 = $this->qrislyOrder('9602', ['expiry_date' => now()->subHours(2)->toDateTimeString()]);

        $this->artisan('orders:expire-unpaid')->assertSuccessful();

        $this->assertSame(OrderStatus::New, $order2->fresh()->status);
        $this->assertSame(PaymentStatus::Pending, $order2->fresh()->payment_status);
        $this->assertSame(
            TransactionStatus::Pending,
            PaymentTransaction::query()->where('order_id', $order2->id)->where('reference', '9622')->first()?->status,
        );
    }

    public function test_unentitled_payment_api_still_verifies_on_staff_cancel_while_normal_sync_sends_nothing(): void
    {
        $this->applyTier('starter')
            ->withPaymentStatus('KOMPAY-UNENT-9701', 'PAID', 50000)
            ->apply();

        $order = $this->fixtures->createOrderWithShipment(
            $this->fixtures->createVerifiedCustomer(),
            [
                'status' => OrderStatus::New,
                'payment_status' => PaymentStatus::Pending,
                'payment_method_id' => $this->fixtures->paymentMethods['bca']->id,
                'price_amount' => 50000,
                'metadata' => ['komerce' => [
                    'payment_type' => 'bank_transfer',
                    'channel_code' => 'BCA',
                    'provider' => 'payment_api',
                    'payment_ref' => 'KOMPAY-UNENT-9701',
                ]],
            ],
            [],
            ['amount' => 50000, 'reference' => 'KOMPAY-UNENT-9701', 'metadata' => ['komerce_provider' => 'payment_api']],
        )['order'];

        $this->observeVendorCapability('payment', 401, 'Invalid API key');

        $this->assertNotNull(resolve(PaymentActions::class)->reconciler($order));
        $this->assertSame(SyncOrderPayment::NOT_PAID, resolve(SyncOrderPayment::class)->handle($order));
        Http::assertNothingSent();

        resolve(CancelOrderWithProviders::class)->handle($order);

        Http::assertSent(static fn (Request $req): bool => str_contains($req->url(), '/api/v1/user/payment/status/KOMPAY-UNENT-9701'));
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertNotSame(OrderStatus::Cancelled, $order->fresh()->status);
    }

    private function assertNothingCharged(): void
    {
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/qrisly/generate-qris')
            || str_contains($request->url(), '/user/payment/create'));
    }
}
