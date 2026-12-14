<?php

declare(strict_types=1);

namespace Tests\Feature\Midtrans;

use App\Actions\Orders\CancelOrderWithProviders;
use App\Actions\Orders\MarkOrderPaid;
use App\Actions\Orders\RetryOrderPayment;
use App\Actions\Orders\SyncOrderPayment;
use App\Integrations\Midtrans\Actions\RetryMidtransPayment;
use App\Integrations\Midtrans\Actions\SyncMidtransPayment;
use App\Payment\Exceptions\PaymentRetryRefused;
use App\Payment\PaymentActions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Models\PaymentTransaction;
use Tests\TestCase;

/**
 * A Midtrans attempt lives in the environment (sandbox or production
 * account) that created it, and a new attempt is kept only while the order
 * is still unpaid when it is written.
 */
final class MidtransAttemptOwnershipTest extends TestCase
{
    use InteractsWithMidtrans;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withMidtrans();
    }

    public function test_a_production_attempt_is_neither_shown_read_replaced_nor_expired_with_a_sandbox_key(): void
    {
        Http::fake();
        $order = $this->attemptIn('production', expiresAt: now()->subHours(2)->toIso8601String());
        $payments = resolve(PaymentActions::class);

        $this->assertNull($payments->forOrder($order), 'Its Snap link belongs to the production account.');
        $this->assertFalse($payments->canRetry($order));
        $this->assertSame(SyncOrderPayment::NOT_PAID, resolve(SyncOrderPayment::class)->handle($order));

        try {
            resolve(RetryMidtransPayment::class)->handle($order);
            $this->fail('A production attempt was replaced through the sandbox account.');
        } catch (PaymentRetryRefused $e) {
            $this->assertSame(PaymentRetryRefused::NOT_ELIGIBLE, $e->reason);
        }

        // Past its expiry, but inside the local grace: the sandbox key cannot close it.
        $this->artisan('orders:expire-unpaid')->assertSuccessful();
        $this->assertSame(OrderStatus::New, $order->refresh()->status);

        Http::assertNothingSent();
        $this->assertSame(PaymentStatus::Pending, $order->payment_status);
    }

    /**
     * The sandbox account knows its own "ORD-2026-0001" (its simulator may
     * have settled it): a notification naming the production attempt reads
     * nothing there and settles nothing, also when only the attempt's own
     * record names its environment.
     */
    #[DataProvider('productionAttempts')]
    public function test_a_notification_for_an_attempt_of_the_other_environment_reads_nothing(string $orderEnvironment): void
    {
        Http::fake(['*' => Http::response($this->statusBody('ORD-2026-0001', 'settlement'))]);
        $order = $this->attemptIn($orderEnvironment);
        PaymentTransaction::query()->where('order_id', $order->id)->update(['metadata' => json_encode(['environment' => 'production'])]);

        $this->postNotification([
            'order_id' => 'ORD-2026-0001',
            'status_code' => '200',
            'gross_amount' => '150000.00',
            'transaction_status' => 'settlement',
        ]);

        $this->assertSame(SyncMidtransPayment::LOOKUP_FAILED, resolve(SyncMidtransPayment::class)->reconcile($order));
        $this->assertSame(PaymentStatus::Pending, $order->refresh()->payment_status);
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function productionAttempts(): array
    {
        return [
            'the order names it' => ['production'],
            'only its attempt names it' => ['sandbox'],
        ];
    }

    public function test_a_sandbox_attempt_is_replaced_without_asking_the_production_account(): void
    {
        config()->set('midtrans.server_key', 'Mid-server-live-key');
        config()->set('midtrans.is_production', true);
        Http::fake(['*' => Http::response(['token' => 'live-token', 'redirect_url' => 'https://app.midtrans.com/snap/v4/redirection/live-token'], 201)]);
        $order = $this->attemptIn('sandbox');

        $this->assertTrue(resolve(PaymentActions::class)->canRetry($order));
        $action = resolve(RetryOrderPayment::class)->handle($order);

        $this->assertSame('ORD-2026-0001~2', $action['data']['payment_id']);
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/v2/'));
        $this->assertSame(
            ['ORD-2026-0001' => TransactionStatus::Failed, 'ORD-2026-0001~2' => TransactionStatus::Pending],
            PaymentTransaction::query()->where('order_id', $order->id)->orderBy('id')->get()
                ->mapWithKeys(static fn (PaymentTransaction $t): array => [$t->reference => $t->status])->all(),
        );
    }

    public function test_a_production_order_that_replaced_a_sandbox_attempt_still_reconciles_retries_cancels_and_expires(): void
    {
        $order = $this->attemptIn('sandbox', expiresAt: now()->subMinute()->toIso8601String());

        config()->set('midtrans.server_key', 'Mid-server-live-key');
        config()->set('midtrans.is_production', true);

        $snapCount = 0;
        Http::fake(function (Request $request) use (&$snapCount) {
            if (str_contains($request->url(), '/snap/v1/transactions')) {
                $snapCount++;

                return Http::response([
                    'token' => 'live-token-'.$snapCount,
                    'redirect_url' => 'https://app.midtrans.com/snap/v4/redirection/live-token-'.$snapCount,
                ], 201);
            }

            preg_match('#/v2/([^/]+)/#', $request->url(), $matches);
            $requestedId = rawurldecode($matches[1] ?? '');

            return Http::response([...$this->statusBody($requestedId, 'expire'), 'status_code' => '407']);
        });

        // Replace sandbox attempt with production attempt ~2.
        resolve(RetryOrderPayment::class)->handle($order);

        // Expire ~2 unpaid: reconcile, retry (~3), and cancel all succeed
        // without ever querying the production API for the sandbox attempt.
        $meta = json_decode((string) $order->fresh()->getAttribute('metadata'), true);
        $meta['midtrans']['expires_at'] = now()->subDays(3)->toIso8601String();
        $order->forceFill(['metadata' => json_encode($meta)])->save();

        $this->assertSame(SyncMidtransPayment::FAILED, resolve(SyncMidtransPayment::class)->reconcile($order->fresh()));

        $retried = resolve(RetryOrderPayment::class)->handle($order->fresh());
        $this->assertSame('ORD-2026-0001~3', $retried['data']['payment_id']);

        $meta = json_decode((string) $order->fresh()->getAttribute('metadata'), true);
        $meta['midtrans']['expires_at'] = now()->subDays(3)->toIso8601String();
        $order->forceFill(['metadata' => json_encode($meta)])->save();

        $this->artisan('orders:expire-unpaid')->assertSuccessful();
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);

        // Also confirm direct staff cancel works on a separate order in the same state.
        $order2 = $this->initiatedOrder('ORD-2026-0002', now()->subMinute()->toIso8601String(), ['number' => 'ORD-2026-0002']);
        $meta2 = json_decode((string) $order2->getAttribute('metadata'), true);
        $meta2['midtrans']['environment'] = 'sandbox';
        $order2->forceFill(['metadata' => json_encode($meta2)])->save();

        resolve(RetryOrderPayment::class)->handle($order2->fresh());
        resolve(CancelOrderWithProviders::class)->handle($order2->fresh());
        $this->assertSame(OrderStatus::Cancelled, $order2->fresh()->status);

        Http::assertNotSent(static fn (Request $req): bool => str_ends_with($req->url(), '/v2/ORD-2026-0001/status')
            || str_ends_with($req->url(), '/v2/ORD-2026-0002/status'));
    }

    public function test_an_attempt_created_while_the_order_was_settled_is_closed_and_never_recorded(): void
    {
        $order = $this->initiatedOrder(expiresAt: now()->subMinute()->toIso8601String());
        $expired = [...$this->statusBody('ORD-2026-0001', 'expire'), 'status_code' => '407'];
        $newExpired = [...$this->statusBody('ORD-2026-0001~2', 'expire'), 'status_code' => '407'];

        Http::fake(function (Request $request) use ($order, $expired, $newExpired) {
            if ($request->url() === self::SNAP_URL) {
                // While Snap creates the new attempt, the old one's late
                // settlement lands.
                resolve(MarkOrderPaid::class)->handle(Order::query()->findOrFail($order->id), 'midtrans', 'ORD-2026-0001', 150000);

                return Http::response(['token' => 'snap-token-2', 'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/snap-token-2'], 201);
            }

            return Http::response(str_contains($request->url(), '0001~2') || str_contains($request->url(), '0001%7E2') ? $newExpired : $expired);
        });

        try {
            resolve(RetryOrderPayment::class)->handle($order);
            $this->fail('A new attempt was kept for a paid order.');
        } catch (PaymentRetryRefused $e) {
            $this->assertSame(PaymentRetryRefused::ALREADY_PAID, $e->reason);
        }

        $order->refresh();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame('ORD-2026-0001', json_decode((string) $order->getAttribute('metadata'), true)['midtrans']['order_id']);
        $this->assertFalse(PaymentTransaction::query()->where('order_id', $order->id)->where('reference', 'ORD-2026-0001~2')->exists());
        Http::assertSent(static fn (Request $request): bool => str_contains($request->url(), '0001~2/status') || str_contains($request->url(), '0001%7E2/status'));
    }

    private function attemptIn(string $environment, ?string $expiresAt = null): Order
    {
        $order = $this->initiatedOrder(expiresAt: $expiresAt ?? now()->subMinute()->toIso8601String());
        $metadata = json_decode((string) $order->getAttribute('metadata'), true);
        $metadata['midtrans']['environment'] = $environment;
        $order->forceFill(['metadata' => json_encode($metadata)])->save();

        return $order->refresh();
    }
}
