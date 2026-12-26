<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Actions\Orders\RecordPaymentDispute;
use App\Livewire\Shopper\OrderFinanceOpsPanel;
use App\Livewire\Shopper\Pages\PaymentDisputes;
use App\Models\PaymentDispute;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderRefund;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A provider may report a payment in another currency than the order's
 * (Midtrans keeps the currency it reports). That money is named in its own
 * currency: never added to the order's money, never shown in the order's
 * currency, never booked as a refund of that many rupiah.
 */
final class ForeignCurrencyPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->customer = User::factory()->create(['email_verified_at' => now()]);
    }

    public function test_money_that_cannot_be_used_is_named_per_currency(): void
    {
        $order = $this->voidedOrder();
        $this->dispute($order, 'LATE-IDR', 150000, 'IDR');
        $this->dispute($order, 'LATE-USD', 1000, 'USD');

        $this->actingAs($this->customer)->get(route('account.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('unusablePayments', [
                ['amount' => 150000, 'currency' => 'IDR'],
                ['amount' => 1000, 'currency' => 'USD'],
            ]));

        Sanctum::actingAs($this->customer);
        $this->getJson('/api/v1/orders/ORD-FX-1')
            ->assertOk()
            // Builds that read one amount format it in the order's currency: only that currency's money.
            ->assertJsonPath('data.unusable_payment', 150000)
            ->assertJsonPath('data.unusable_payments', [
                ['amount' => 150000, 'currency' => 'IDR'],
                ['amount' => 1000, 'currency' => 'USD'],
            ]);

        PaymentDispute::query()->where('reference', 'LATE-IDR')->update(['status' => PaymentDispute::STATUS_DISMISSED]);

        $this->getJson('/api/v1/orders/ORD-FX-1')
            ->assertOk()
            ->assertJsonPath('data.unusable_payment', 0)
            ->assertJsonPath('data.unusable_payments', [['amount' => 1000, 'currency' => 'USD']]);
    }

    public function test_the_order_panel_asks_what_went_back_for_money_paid_in_another_currency(): void
    {
        $order = $this->voidedOrder();
        $dispute = $this->dispute($order, 'LATE-USD', 1000, 'USD');

        $panel = Livewire::actingAs($this->admin())
            ->test(OrderFinanceOpsPanel::class, ['order' => $order])
            ->assertSee('Nominal: <strong>'.shopper_money_format(1000, 'USD').'</strong>', false)
            ->assertSeeHtml('wire:model="disputeRefundAmounts.'.$dispute->id.'"')
            ->call('resolveDisputeRefund', $dispute->id)
            ->assertHasErrors(['disputeRefundAmounts.'.$dispute->id => 'required']);

        $this->assertSame(0, OrderRefund::query()->where('order_id', $order->id)->count());

        $panel->set('disputeRefundAmounts.'.$dispute->id, 160000)
            ->call('resolveDisputeRefund', $dispute->id)
            ->assertHasNoErrors();

        $this->assertBookedInRupiah($order, 160000);
    }

    public function test_the_dispute_queue_asks_what_went_back_for_money_paid_in_another_currency(): void
    {
        $order = $this->voidedOrder();
        $dispute = $this->dispute($order, 'LATE-USD', 1000, 'USD');

        $queue = Livewire::actingAs($this->admin())
            ->test(PaymentDisputes::class)
            ->callTableAction('resolveRefundAction', $dispute, data: ['reference' => 'TRF-1', 'notes' => 'Cek mutasi'])
            ->assertHasTableActionErrors(['amount' => 'required']);

        $this->assertSame(0, OrderRefund::query()->where('order_id', $order->id)->count());

        $queue->fillForm(['amount' => 160000])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertBookedInRupiah($order, 160000);
    }

    public function test_the_dispute_queue_takes_an_amount_below_one_in_a_currency_with_cents(): void
    {
        $order = $this->voidedOrder();
        $order->forceFill(['currency_code' => 'USD', 'price_amount' => 1000])->save();
        $dispute = $this->dispute($order, 'LATE-IDR', 8000, 'IDR');

        Livewire::actingAs($this->admin())
            ->test(PaymentDisputes::class)
            ->callTableAction('resolveRefundAction', $dispute, data: ['amount' => '0.50', 'reference' => 'TRF-1', 'notes' => 'Cek mutasi'])
            ->assertHasNoTableActionErrors();

        $refund = OrderRefund::query()->where('order_id', $order->id)->sole();
        $this->assertSame([50, 'USD'], [(int) $refund->amount, $refund->currency]);
        $this->actingAs($this->customer)->get(route('account.orders.invoice', $order))
            ->assertOk()
            ->assertDontSee('Rp')
            ->assertSeeInOrder(['Total Tagihan', 'US$10,00', 'Total Refund Disetujui', '-US$0,50']);
    }

    private function assertBookedInRupiah(Order $order, int $amount): void
    {
        $refund = OrderRefund::query()->where('order_id', $order->id)->sole();
        $this->assertSame([$amount, 'IDR'], [(int) $refund->amount, $refund->currency]);

        $this->actingAs($this->customer)->get(route('account.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('refundedTotal', $amount)->where('unusablePayments', []));
        $this->actingAs($this->customer)->get(route('account.orders.invoice', $order))
            ->assertOk()
            ->assertSeeInOrder(['Total Refund Disetujui', '-Rp'.number_format($amount, 0, ',', '.')]);
    }

    private function voidedOrder(): Order
    {
        return Order::factory()->create([
            'number' => 'ORD-FX-1',
            'customer_id' => $this->customer->id,
            'shipping_option_id' => null,
            'status' => OrderStatus::Cancelled,
            'payment_status' => PaymentStatus::Voided,
            'price_amount' => 211000,
            'tax_amount' => 0,
            'currency_code' => 'IDR',
        ]);
    }

    private function dispute(Order $order, string $reference, int $amount, string $currency): PaymentDispute
    {
        $dispute = resolve(RecordPaymentDispute::class)->handle(
            order: $order,
            driver: 'midtrans',
            type: PaymentDispute::TYPE_PAID_AFTER_CANCELLATION,
            reference: $reference,
            amount: $amount,
            currencyCode: $currency,
        );
        $this->assertInstanceOf(PaymentDispute::class, $dispute);

        return $dispute;
    }

    private function admin(): User
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }
}
