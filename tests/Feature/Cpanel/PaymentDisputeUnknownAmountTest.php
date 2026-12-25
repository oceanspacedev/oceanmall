<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Actions\Orders\RecordOrderRefund;
use App\Livewire\Shopper\OrderFinanceOpsPanel;
use App\Livewire\Shopper\Pages\PaymentDisputes;
use App\Models\PaymentDispute;
use App\Models\User;
use App\Support\OrderRefunds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderRefund;
use Shopper\Core\Models\PaymentMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Throwable;

/**
 * A provider can report money without a usable amount: Midtrans without
 * gross_amount stores null, a fractional gross_amount stores the -1 sentinel.
 * The cpanel showed such a dispute as Rp 0, and one click on its refund booked
 * the order total, which turned a paid order into a refunded one.
 */
final class PaymentDisputeUnknownAmountTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{int|null}> */
    public static function unknownAmounts(): array
    {
        return [
            'missing' => [null],
            'zero' => [0],
            'fraction sentinel' => [-1],
        ];
    }

    #[DataProvider('unknownAmounts')]
    public function test_order_panel_asks_for_an_amount_before_refunding_an_unknown_dispute(?int $amount): void
    {
        $admin = $this->admin();
        $order = $this->paidOrder();
        $dispute = $this->dispute($order, $amount);

        $panel = Livewire::actingAs($admin)
            ->test(OrderFinanceOpsPanel::class, ['order' => $order])
            ->assertSee('Nominal tidak diketahui')
            ->assertSee('Nilai pesanan '.shopper_money_format(150000, 'IDR'))
            ->assertSeeHtml('wire:model="disputeRefundAmounts.'.$dispute->id.'"')
            ->call('resolveDisputeRefund', $dispute->id)
            ->assertHasErrors(['disputeRefundAmounts.'.$dispute->id => 'required'])
            ->set('disputeRefundAmounts.'.$dispute->id, 0)
            ->call('resolveDisputeRefund', $dispute->id)
            ->assertHasErrors(['disputeRefundAmounts.'.$dispute->id => 'min']);

        $this->assertNoRefund($order, $dispute, $amount);

        $panel->set('disputeRefundAmounts.'.$dispute->id, 40000)
            ->call('resolveDisputeRefund', $dispute->id)
            ->assertHasNoErrors();

        $this->assertRefunded($order, $dispute, 40000);
        $this->assertSame($amount, $dispute->fresh()->amount, 'The dispute keeps what the provider reported.');
    }

    public function test_order_panel_refunds_a_known_dispute_in_one_click(): void
    {
        $admin = $this->admin();
        $order = $this->paidOrder();
        $dispute = $this->dispute($order, 150000);

        Livewire::actingAs($admin)
            ->test(OrderFinanceOpsPanel::class, ['order' => $order])
            ->assertDontSee('Nominal tidak diketahui')
            ->assertDontSeeHtml('wire:model="disputeRefundAmounts.')
            ->assertSee('Nominal: <strong>'.shopper_money_format(150000, 'IDR').'</strong>', false)
            ->call('resolveDisputeRefund', $dispute->id)
            ->assertHasNoErrors();

        $this->assertRefunded($order, $dispute, 150000);
    }

    #[DataProvider('unknownAmounts')]
    public function test_queue_asks_for_an_amount_before_refunding_an_unknown_dispute(?int $amount): void
    {
        $admin = $this->admin();
        $order = $this->paidOrder();
        $dispute = $this->dispute($order, $amount);

        $queue = Livewire::actingAs($admin)
            ->test(PaymentDisputes::class)
            ->assertCanSeeTableRecords([$dispute])
            ->assertSee('Nominal tidak diketahui')
            ->assertSee('Nilai pesanan '.shopper_money_format(150000, 'IDR'))
            ->callTableAction('resolveRefundAction', $dispute, data: ['reference' => 'TRF-1', 'notes' => 'Cek mutasi'])
            ->assertHasTableActionErrors(['amount' => 'required']);

        $this->assertNoRefund($order, $dispute, $amount);

        $queue->fillForm(['amount' => 40000])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertRefunded($order, $dispute, 40000);
        $this->assertSame($amount, $dispute->fresh()->amount, 'The dispute keeps what the provider reported.');
    }

    public function test_queue_refunds_a_known_dispute_at_its_amount(): void
    {
        $admin = $this->admin();
        $order = $this->paidOrder();
        $dispute = $this->dispute($order, 150000);

        Livewire::actingAs($admin)
            ->test(PaymentDisputes::class)
            ->assertDontSee('Nominal tidak diketahui')
            ->callTableAction('resolveRefundAction', $dispute, data: ['amount' => 1, 'reference' => 'TRF-1', 'notes' => 'Cek mutasi'])
            ->assertHasNoTableActionErrors();

        $this->assertRefunded($order, $dispute, 150000);
    }

    public function test_queue_has_no_endpoint_that_refunds_the_order_total(): void
    {
        $admin = $this->admin();
        $order = $this->paidOrder();
        $dispute = $this->dispute($order, null);

        try {
            Livewire::actingAs($admin)->test(PaymentDisputes::class)->call('resolveWithRefund', $dispute->id);
        } catch (Throwable) {
            // A method that no longer exists is the expected answer.
        }

        $this->assertNoRefund($order, $dispute, null);
    }

    private function assertNoRefund(Order $order, PaymentDispute $dispute, ?int $amount): void
    {
        $this->assertSame(0, OrderRefund::query()->where('order_id', $order->id)->count());
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame(PaymentDispute::STATUS_OPEN, $dispute->fresh()->status);
        $this->assertSame($amount, $dispute->fresh()->amount);
    }

    private function assertRefunded(Order $order, PaymentDispute $dispute, int $amount): void
    {
        $refunds = OrderRefund::query()->where('order_id', $order->id)->get();
        $this->assertCount(1, $refunds);
        $this->assertSame($amount, (int) $refunds->first()->amount);
        $this->assertSame($dispute->id, (int) $refunds->first()->payment_dispute_id);
        // The second payment went back; the order keeps the one it holds, and
        // that one can still be refunded in full.
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertSame(0, OrderRefunds::of($order));
        resolve(RecordOrderRefund::class)->handle($order, 150000, 'Barang diretur', User::factory()->create());
        $this->assertSame(PaymentStatus::Refunded, $order->fresh()->payment_status);
        $this->assertSame(150000, OrderRefunds::of($order));
        $this->assertSame(PaymentDispute::STATUS_RESOLVED_REFUNDED, $dispute->fresh()->status);
    }

    private function dispute(Order $order, ?int $amount): PaymentDispute
    {
        return PaymentDispute::query()->create([
            'order_id' => $order->id,
            'driver' => 'midtrans',
            'type' => PaymentDispute::TYPE_DOUBLE_PAYMENT,
            'status' => PaymentDispute::STATUS_OPEN,
            'reference' => $order->number,
            'amount' => $amount,
            'expected_amount' => 150000,
            'currency_code' => 'IDR',
        ]);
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
        $method = PaymentMethod::factory()->create(['driver' => 'manual', 'is_enabled' => true]);

        return Order::factory()->create([
            'number' => 'ORD-QA-'.uniqid(),
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'price_amount' => 150000,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => 'unfulfilled',
            'payment_method_id' => $method->id,
        ]);
    }
}
