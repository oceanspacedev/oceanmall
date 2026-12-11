<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Actions\Orders\MarkOrderPaid;
use App\Models\PaymentDispute;
use Illuminate\Support\Facades\Event;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Events\Orders\OrderPaid;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Models\PaymentTransaction;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;

/**
 * A refunded order that was never cancelled is still closed to new money:
 * neither a repeated provider callback nor a manual-transfer proof approval
 * (both go through MarkOrderPaid) writes a capture or turns it back to paid.
 * A partially refunded order counts as paid already. Checked by the order
 * payment model as RefundedOrderNeverRepaid.
 */
final class RefundedOrderStaysRefundedTest extends VendorPackageTierTestCase
{
    public function test_a_proof_approval_never_repays_a_refunded_order(): void
    {
        $order = $this->paidOrder(PaymentStatus::Refunded);
        Event::fake([OrderPaid::class]);

        $verdict = resolve(MarkOrderPaid::class)->handle($order, 'manual', 'proof-2-'.$order->number, (int) $order->price_amount);

        $this->assertSame(MarkOrderPaid::CANCELLED_ORDER, $verdict);
        $this->assertSame(PaymentStatus::Refunded, $order->refresh()->payment_status);
        $this->assertSame(0, PaymentTransaction::query()->where('order_id', $order->id)->where('driver', 'manual')->count());
        Event::assertNotDispatched(OrderPaid::class);
    }

    public function test_a_proof_approval_never_repays_a_partially_refunded_order(): void
    {
        $order = $this->paidOrder(PaymentStatus::PartiallyRefunded);
        Event::fake([OrderPaid::class]);

        $verdict = resolve(MarkOrderPaid::class)->handle($order, 'manual', 'proof-2-'.$order->number, (int) $order->price_amount);

        $this->assertSame(MarkOrderPaid::ALREADY_PROCESSED, $verdict);
        $this->assertSame(PaymentStatus::PartiallyRefunded, $order->refresh()->payment_status);
        Event::assertNotDispatched(OrderPaid::class);
    }

    public function test_a_repeated_callback_of_the_capture_leaves_a_refunded_order_alone(): void
    {
        $order = $this->paidOrder(PaymentStatus::Refunded);
        Event::fake([OrderPaid::class]);

        $this->postSignedKomercePaymentWebhook(['payment_id' => 'KOMPAY-REF-1', 'status' => 'PAID', 'amount' => 112000])->assertOk();

        $this->assertSame(PaymentStatus::Refunded, $order->refresh()->payment_status);
        $this->assertSame(0, PaymentDispute::query()->where('order_id', $order->id)->count());
        Event::assertNotDispatched(OrderPaid::class);
    }

    public function test_another_paid_charge_of_a_refunded_order_is_a_double_payment(): void
    {
        $order = $this->paidOrder(PaymentStatus::Refunded);
        PaymentTransaction::query()->create([
            'order_id' => $order->id, 'driver' => 'komerce', 'type' => 'initiate', 'status' => TransactionStatus::Failed,
            'amount' => 112000, 'currency_code' => 'IDR', 'reference' => 'KOMPAY-REF-2',
        ]);

        $this->postSignedKomercePaymentWebhook(['payment_id' => 'KOMPAY-REF-2', 'status' => 'PAID', 'amount' => 112000])->assertOk();

        $this->assertSame(PaymentStatus::Refunded, $order->refresh()->payment_status);
        $this->assertDatabaseHas((new PaymentDispute)->getTable(), [
            'order_id' => $order->id, 'reference' => 'KOMPAY-REF-2', 'type' => PaymentDispute::TYPE_DOUBLE_PAYMENT,
        ]);
    }

    private function paidOrder(PaymentStatus $refunded): Order
    {
        $this->applyTier('starter')
            ->withPaymentStatus('KOMPAY-REF-1', 'PAID', 112000)
            ->withPaymentStatus('KOMPAY-REF-2', 'PAID', 112000)
            ->apply();

        $order = $this->fixtures->createOrderWithShipment(
            $this->fixtures->createVerifiedCustomer(),
            ['status' => OrderStatus::New, 'payment_status' => PaymentStatus::Pending, 'price_amount' => 112000,
                'metadata' => ['komerce' => ['payment_ref' => 'KOMPAY-REF-1']]],
            [],
            ['amount' => 112000, 'reference' => 'KOMPAY-REF-1'],
        )['order'];

        resolve(MarkOrderPaid::class)->handle($order, 'komerce', 'KOMPAY-REF-1', 112000);
        $order->refresh()->forceFill(['payment_status' => $refunded])->save();

        return $order;
    }
}
