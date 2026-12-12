<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Livewire\Shopper\OrderFinanceOpsPanel;
use App\Models\PaymentDispute;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderRefund;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A-CP-01: a refund sends money back, so the order must have received it.
 * The panel hid the form on an unpaid order, but its recordRefund() still
 * booked a refund and turned the order "refunded".
 */
final class RefundRequiresPaymentTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{PaymentStatus}> */
    public static function unpaidStatuses(): array
    {
        return [
            'pending' => [PaymentStatus::Pending],
            'authorized' => [PaymentStatus::Authorized],
            'voided' => [PaymentStatus::Voided],
        ];
    }

    #[DataProvider('unpaidStatuses')]
    public function test_staff_cannot_record_a_refund_on_an_order_that_was_never_paid(PaymentStatus $status): void
    {
        $order = $this->order(OrderStatus::New, $status);

        Livewire::actingAs($this->admin())
            ->test(OrderFinanceOpsPanel::class, ['order' => $order])
            ->set('refundAmount', 150000)
            ->set('refundReason', 'refund tanpa pembayaran')
            ->call('recordRefund')
            ->assertNotified('Gagal memproses refund.');

        $this->assertSame(0, OrderRefund::query()->where('order_id', $order->id)->count());
        $this->assertSame(0, PaymentTransaction::query()->where('order_id', $order->id)
            ->where('type', TransactionType::Refund)->count());
        $this->assertSame($status, $order->fresh()->payment_status);
    }

    public function test_a_paid_order_is_still_refunded(): void
    {
        $order = $this->order(OrderStatus::Processing, PaymentStatus::Paid);

        Livewire::actingAs($this->admin())
            ->test(OrderFinanceOpsPanel::class, ['order' => $order])
            ->set('refundAmount', 50000)
            ->set('refundReason', 'refund sebagian')
            ->call('recordRefund')
            ->assertNotified('Refund berhasil dicatat ke buku besar.');

        $this->assertSame(50000, (int) OrderRefund::query()->where('order_id', $order->id)->sum('amount'));
        $this->assertSame(PaymentStatus::PartiallyRefunded, $order->fresh()->payment_status);
    }

    /** Money paid after the order was cancelled is held by the dispute, not by the order. */
    public function test_a_dispute_on_a_cancelled_unpaid_order_is_still_refunded(): void
    {
        $order = $this->order(OrderStatus::Cancelled, PaymentStatus::Voided);
        $dispute = PaymentDispute::query()->create([
            'order_id' => $order->id,
            'driver' => 'manual',
            'type' => PaymentDispute::TYPE_PAID_AFTER_CANCELLATION,
            'status' => PaymentDispute::STATUS_OPEN,
            'reference' => $order->number,
            'amount' => 150000,
            'expected_amount' => 150000,
            'currency_code' => 'IDR',
        ]);

        Livewire::actingAs($this->admin())
            ->test(OrderFinanceOpsPanel::class, ['order' => $order])
            ->call('resolveDisputeRefund', $dispute->id);

        $this->assertSame(150000, (int) OrderRefund::query()->where('order_id', $order->id)->sum('amount'));
        $this->assertSame(PaymentDispute::STATUS_RESOLVED_REFUNDED, $dispute->fresh()->status);
        $this->assertSame(PaymentStatus::Voided, $order->fresh()->payment_status);
    }

    private function admin(): User
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }

    private function order(OrderStatus $status, PaymentStatus $paymentStatus): Order
    {
        return Order::factory()->create([
            'number' => 'ORD-RF-'.uniqid(),
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'price_amount' => 150000,
            'status' => $status,
            'payment_status' => $paymentStatus,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ]);
    }
}
