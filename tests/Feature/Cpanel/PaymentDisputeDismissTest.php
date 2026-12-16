<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Actions\Orders\RecordOrderRefund;
use App\Livewire\Shopper\OrderFinanceOpsPanel;
use App\Livewire\Shopper\Pages\PaymentDisputes;
use App\Models\OrderNote;
use App\Models\PaymentDispute;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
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

    /**
     * The refund and the dispute's resolution commit together: a request that
     * stops after booking the refund leaves neither, so the dispute cannot be
     * closed afterwards with the money already gone.
     */
    public function test_order_panel_books_no_refund_when_the_dispute_cannot_be_settled(): void
    {
        $admin = $this->admin();
        $order = $this->paidOrder();
        $dispute = $this->dispute($order);
        $panel = Livewire::actingAs($admin)->test(OrderFinanceOpsPanel::class, ['order' => $order]);
        $this->failWhenSettled();

        $this->assertThrows(static fn () => $panel->call('resolveDisputeRefund', $dispute->id), RuntimeException::class);

        $this->assertNothingBooked($order, $dispute, PaymentDispute::STATUS_OPEN);
    }

    public function test_dispute_queue_books_no_refund_when_the_dispute_cannot_be_settled(): void
    {
        $admin = $this->admin();
        $order = $this->paidOrder();
        $dispute = $this->dispute($order);
        $queue = Livewire::actingAs($admin)->test(PaymentDisputes::class);
        $this->failWhenSettled();

        $this->assertThrows(
            static fn () => $queue->callTableAction('resolveRefundAction', $dispute, data: ['reference' => 'TRF-1', 'notes' => 'Cek mutasi']),
            RuntimeException::class,
        );

        $this->assertNothingBooked($order, $dispute, PaymentDispute::STATUS_OPEN);
    }

    /** @return array<string, array{string}> */
    public static function competingOutcomes(): array
    {
        return [
            'closed by another staff member' => [PaymentDispute::STATUS_DISMISSED],
            'refunded by another staff member' => [PaymentDispute::STATUS_RESOLVED_REFUNDED],
        ];
    }

    /**
     * Another staff member settles the dispute after this screen read it as
     * open: this refund loses and writes no money.
     */
    #[DataProvider('competingOutcomes')]
    public function test_order_panel_refund_that_loses_the_race_books_nothing(string $competingStatus): void
    {
        $admin = $this->admin();
        $order = $this->paidOrder();
        $dispute = $this->dispute($order);
        $panel = Livewire::actingAs($admin)->test(OrderFinanceOpsPanel::class, ['order' => $order]);
        $this->settleAsTheRefundStarts($dispute, $competingStatus);

        $panel->call('resolveDisputeRefund', $dispute->id);

        $this->assertNothingBooked($order, $dispute, $competingStatus);
        $panel->assertNotified('Sengketa sudah diselesaikan sebelumnya.');
    }

    #[DataProvider('competingOutcomes')]
    public function test_dispute_queue_refund_that_loses_the_race_books_nothing(string $competingStatus): void
    {
        $admin = $this->admin();
        $order = $this->paidOrder();
        $dispute = $this->dispute($order);
        $queue = Livewire::actingAs($admin)->test(PaymentDisputes::class)
            ->mountTableAction('resolveRefundAction', $dispute)
            ->setTableActionData(['reference' => 'TRF-1', 'notes' => 'Cek mutasi']);
        $this->settleAsTheRefundStarts($dispute, $competingStatus);

        $queue->callMountedTableAction();

        $this->assertNothingBooked($order, $dispute, $competingStatus);
        $queue->assertNotified('Sengketa sudah diselesaikan sebelumnya.');
    }

    private function failWhenSettled(): void
    {
        PaymentDispute::saving(static function (PaymentDispute $dispute): void {
            if ($dispute->status === PaymentDispute::STATUS_RESOLVED_REFUNDED) {
                throw new RuntimeException('Request stopped before the dispute was settled.');
            }
        });
    }

    /**
     * Commits the competing settlement after the screen's own checks, as it
     * starts booking the refund.
     */
    private function settleAsTheRefundStarts(PaymentDispute $dispute, string $status): void
    {
        $this->app->resolving(RecordOrderRefund::class, static function () use ($dispute, $status): void {
            DB::table('payment_disputes')->where('id', $dispute->id)->update(['status' => $status]);
        });
    }

    private function assertNothingBooked(Order $order, PaymentDispute $dispute, string $status): void
    {
        $this->assertSame(0, OrderRefund::query()->where('order_id', $order->id)->count());
        $this->assertFalse(PaymentTransaction::query()->where('order_id', $order->id)->where('type', TransactionType::Refund)->exists());
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame($status, $dispute->fresh()->status);
        $this->assertNull($dispute->fresh()->order_refund_id);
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
