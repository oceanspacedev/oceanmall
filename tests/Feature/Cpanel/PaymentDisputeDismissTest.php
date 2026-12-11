<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Livewire\Shopper\OrderFinanceOpsPanel;
use App\Livewire\Shopper\Pages\PaymentDisputes;
use App\Models\OrderNote;
use App\Models\PaymentDispute;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Livewire;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A-CP-02: a dispute settled by a refund stays "Selesai (Refund)". Closing
 * it afterwards filed a refunded case under "Ditutup" and replaced its
 * resolution note while the refund stayed booked.
 */
final class PaymentDisputeDismissTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_panel_cannot_close_a_dispute_settled_by_refund(): void
    {
        $order = $this->paidOrder();
        $dispute = $this->dispute($order);

        Livewire::actingAs($this->admin())
            ->test(OrderFinanceOpsPanel::class, ['order' => $order])
            ->call('resolveDisputeRefund', $dispute->id)
            ->call('dismissDispute', $dispute->id)
            ->assertNotified('Sengketa sudah diselesaikan sebelumnya.');

        $this->assertSettledByRefund($dispute);
    }

    public function test_dispute_queue_has_no_endpoint_that_closes_a_settled_dispute(): void
    {
        $admin = $this->admin();
        $order = $this->paidOrder();
        $dispute = $this->dispute($order);

        Livewire::actingAs($admin)->test(OrderFinanceOpsPanel::class, ['order' => $order])
            ->call('resolveDisputeRefund', $dispute->id);

        $missing = false;

        try {
            Livewire::actingAs($admin)->test(PaymentDisputes::class)->call('dismiss', $dispute->id);
        } catch (MethodNotFoundException) {
            $missing = true;
        }

        $this->assertTrue($missing, 'The dispute queue still exposes dismiss().');

        $this->assertSettledByRefund($dispute);
    }

    public function test_dispute_queue_close_on_a_stale_row_keeps_the_refund_resolution(): void
    {
        $admin = $this->admin();
        $order = $this->paidOrder();
        $dispute = $this->dispute($order);

        $queue = Livewire::actingAs($admin)->test(PaymentDisputes::class)
            ->mountTableAction('dismissAction', $dispute);

        Livewire::actingAs($admin)->test(OrderFinanceOpsPanel::class, ['order' => $order])
            ->call('resolveDisputeRefund', $dispute->id);

        $queue->setTableActionData(['notes' => 'Ditutup dari antrean.'])->callMountedTableAction();

        $this->assertSettledByRefund($dispute);
    }

    public function test_open_dispute_is_closed_with_the_reason_and_an_order_note(): void
    {
        $order = $this->paidOrder();
        $dispute = $this->dispute($order);

        Livewire::actingAs($this->admin())->test(PaymentDisputes::class)
            ->callTableAction('dismissAction', $dispute, data: ['notes' => 'Dana tidak pernah masuk ke rekening toko.'])
            ->assertHasNoTableActionErrors();

        $fresh = $dispute->fresh();
        $this->assertSame(PaymentDispute::STATUS_DISMISSED, $fresh->status);
        $this->assertSame('Dana tidak pernah masuk ke rekening toko.', $fresh->resolution_notes);
        $this->assertTrue(OrderNote::query()->where('order_id', $order->id)
            ->where('body', 'like', '%Sengketa #'.$dispute->id.'%ditutup%')->exists());
    }

    private function assertSettledByRefund(PaymentDispute $dispute): void
    {
        $fresh = $dispute->fresh();
        $this->assertSame(PaymentDispute::STATUS_RESOLVED_REFUNDED, $fresh->status);
        $this->assertNotNull($fresh->order_refund_id);
        $this->assertSame('Diselesaikan dengan pencatatan refund.', $fresh->resolution_notes);
    }

    private function admin(): User
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }

    private function paidOrder(): Order
    {
        return Order::factory()->create([
            'number' => 'ORD-DSP-'.uniqid(),
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'price_amount' => 150000,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ]);
    }

    private function dispute(Order $order): PaymentDispute
    {
        return PaymentDispute::query()->create([
            'order_id' => $order->id,
            'driver' => 'manual',
            'type' => PaymentDispute::TYPE_DOUBLE_PAYMENT,
            'status' => PaymentDispute::STATUS_OPEN,
            'reference' => $order->number,
            'amount' => 150000,
            'expected_amount' => 150000,
            'currency_code' => 'IDR',
        ]);
    }
}
