<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Actions\Orders\MarkOrderPaid;
use App\Models\PaymentDispute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Events\Orders\OrderPaid;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;
use Tests\TestCase;

/**
 * A Stripe capture for an order another payment already settled is a second
 * payment, whichever gateway took the first one: staff must see it as a
 * double-payment dispute. A redelivery of the capture the order already
 * holds is not.
 */
final class StripeCrossDriverDoublePaymentTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_double_payment';

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([OrderPaid::class]);
        config()->set('shopper.payment.drivers.stripe.enabled', true);
        config()->set('shopper.payment.drivers.stripe.credentials.webhook_secret', self::SECRET);
        config()->set('shopper.stripe.webhook_secret', self::SECRET);
    }

    public function test_a_stripe_capture_for_an_order_paid_by_bank_transfer_is_a_double_payment(): void
    {
        $order = $this->orderWithStripeIntent('pi_dbl_1', 'ORD-DBL-1');
        resolve(MarkOrderPaid::class)->handle($order, 'manual', 'TRF-DBL-1', 1000);

        $this->capture('pi_dbl_1')->assertOk()->assertJsonPath('status', MarkOrderPaid::ALREADY_PROCESSED);

        $this->assertDispute($order, 'pi_dbl_1', PaymentDispute::TYPE_DOUBLE_PAYMENT);
        $this->assertSame(PaymentStatus::Paid, $order->refresh()->payment_status);
    }

    public function test_a_stripe_capture_for_an_order_paid_elsewhere_and_refunded_is_a_double_payment(): void
    {
        $order = $this->orderWithStripeIntent('pi_dbl_2', 'ORD-DBL-2');
        resolve(MarkOrderPaid::class)->handle($order, 'komerce', 'KOMPAY-DBL-2', 1000);
        $order->refresh()->forceFill(['payment_status' => PaymentStatus::Refunded, 'status' => OrderStatus::Cancelled])->save();

        $this->capture('pi_dbl_2')->assertOk()->assertJsonPath('status', MarkOrderPaid::CANCELLED_ORDER);

        $this->assertDispute($order, 'pi_dbl_2', PaymentDispute::TYPE_DOUBLE_PAYMENT);
    }

    public function test_a_stripe_capture_for_an_unpaid_cancelled_order_stays_paid_after_cancellation(): void
    {
        $order = $this->orderWithStripeIntent('pi_dbl_3', 'ORD-DBL-3');
        $order->forceFill(['status' => OrderStatus::Cancelled, 'payment_status' => PaymentStatus::Voided])->save();

        $this->capture('pi_dbl_3')->assertOk()->assertJsonPath('status', MarkOrderPaid::CANCELLED_ORDER);

        $this->assertDispute($order, 'pi_dbl_3', PaymentDispute::TYPE_PAID_AFTER_CANCELLATION);
    }

    public function test_a_stripe_capture_of_another_amount_for_an_order_paid_elsewhere_is_a_double_payment(): void
    {
        $order = $this->orderWithStripeIntent('pi_dbl_5', 'ORD-DBL-5');
        resolve(MarkOrderPaid::class)->handle($order, 'manual', 'TRF-DBL-5', 1000);

        // The card was charged IDR 900, not the order's total.
        $this->capture('pi_dbl_5', 90000)->assertOk();

        $this->assertDispute($order, 'pi_dbl_5', PaymentDispute::TYPE_DOUBLE_PAYMENT);
        $this->assertSame(PaymentStatus::Paid, $order->refresh()->payment_status);
    }

    public function test_refunding_the_stray_stripe_charge_keeps_the_order_paid_by_its_own_payment(): void
    {
        $order = $this->orderWithStripeIntent('pi_dbl_6', 'ORD-DBL-6');
        resolve(MarkOrderPaid::class)->handle($order, 'komerce', 'KOMPAY-DBL-6', 1000);
        $this->capture('pi_dbl_6')->assertOk();

        // Staff refund the second payment in full at Stripe.
        $this->event('charge.refunded', [
            'id' => 'ch_dbl_6',
            'object' => 'charge',
            'payment_intent' => 'pi_dbl_6',
            'amount_refunded' => 100000,
        ])->assertOk();

        $order->refresh();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertNotSame(OrderStatus::Cancelled, $order->status);
    }

    public function test_a_redelivered_stripe_capture_records_no_dispute(): void
    {
        $order = $this->orderWithStripeIntent('pi_dbl_4', 'ORD-DBL-4');

        $this->capture('pi_dbl_4')->assertOk()->assertJsonPath('status', MarkOrderPaid::HANDLED);
        $this->capture('pi_dbl_4')->assertOk()->assertJsonPath('status', MarkOrderPaid::ALREADY_PROCESSED);

        // Refunded and closed since: the redelivery still names the order's own capture.
        $order->refresh()->forceFill(['payment_status' => PaymentStatus::Refunded, 'status' => OrderStatus::Cancelled])->save();
        $this->capture('pi_dbl_4')->assertOk()->assertJsonPath('status', MarkOrderPaid::CANCELLED_ORDER);

        $this->assertSame(0, PaymentDispute::query()->where('order_id', $order->id)->count());
        Event::assertDispatchedTimes(OrderPaid::class, 1);
    }

    public function test_a_full_refund_arriving_before_its_capture_cancels_the_order_and_ignores_the_late_capture(): void
    {
        $order = $this->orderWithStripeIntent('pi_oo_1', 'ORD-OO-1');

        $this->event('charge.refunded', [
            'id' => 'ch_oo_1',
            'object' => 'charge',
            'payment_intent' => 'pi_oo_1',
            'amount_refunded' => 100000,
        ])->assertOk()->assertJsonPath('status', 'handled');

        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame(PaymentStatus::Refunded, $order->payment_status);

        $this->capture('pi_oo_1')->assertOk()->assertJsonPath('status', MarkOrderPaid::ALREADY_PROCESSED);

        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame(PaymentStatus::Refunded, $order->payment_status);
        $this->assertSame(0, PaymentDispute::query()->where('order_id', $order->id)->count());
        Event::assertNotDispatched(OrderPaid::class);
    }

    private function orderWithStripeIntent(string $intentId, string $number): Order
    {
        $order = Order::factory()->create([
            'number' => $number,
            'currency_code' => 'IDR',
            'price_amount' => 1000,
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
        ]);

        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'driver' => 'stripe',
            'type' => TransactionType::Initiate,
            'status' => TransactionStatus::Pending,
            'amount' => 1000,
            'currency_code' => 'IDR',
            'reference' => $intentId,
        ]);

        return $order;
    }

    private function assertDispute(Order $order, string $reference, string $type): void
    {
        $this->assertSame(1, PaymentDispute::query()->where('order_id', $order->id)->count());
        $this->assertDatabaseHas((new PaymentDispute)->getTable(), [
            'order_id' => $order->id,
            'driver' => 'stripe',
            'reference' => $reference,
            'type' => $type,
            'status' => PaymentDispute::STATUS_OPEN,
        ]);
    }

    /**
     * A payment_intent.succeeded, by default for the order's whole total
     * (IDR 1000 is 100000 in Stripe's minor units).
     */
    private function capture(string $intentId, int $amount = 100000): TestResponse
    {
        return $this->event('payment_intent.succeeded', [
            'id' => $intentId,
            'object' => 'payment_intent',
            'amount' => $amount,
            'amount_received' => $amount,
        ], 'evt_'.$intentId);
    }

    /**
     * A Stripe event signed the way Stripe signs it.
     *
     * @param  array<string, mixed>  $object
     */
    private function event(string $type, array $object, ?string $id = null): TestResponse
    {
        $body = (string) json_encode([
            'id' => $id ?? 'evt_'.$object['id'],
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => $object],
        ]);
        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$body}", self::SECRET);

        return $this->call('POST', '/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], $body);
    }
}
