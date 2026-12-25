<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Actions\Orders\RecordOrderRefund;
use App\Livewire\Shopper\Dashboard\OperationalAlerts;
use App\Livewire\Shopper\OrderFinanceOpsPanel;
use App\Livewire\Shopper\Pages\OrderDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderRefund;
use Shopper\Core\Models\PaymentMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * D-L1-006 (production readiness, lane L1). Cancelling a paid order in cpanel
 * opens a refund ticket (awaiting); recording the refund in the order's refund
 * ledger then added a second row instead of settling the ticket. One 88.900
 * order showed "Total Refund -Rp 177.800" on the cpanel summary and on the
 * invoice, while the ledger said 88.900.
 */
final class CancelRefundTicketTest extends TestCase
{
    use RefreshDatabase;

    public function test_recording_the_refund_settles_the_cancellation_ticket(): void
    {
        Http::preventStrayRequests();
        $admin = $this->admin();
        $order = $this->paidOrder(88900);

        Livewire::actingAs($admin)
            ->test(OrderDetail::class, ['order' => $order])
            ->callAction('cancelOrder', data: ['reason' => 'Stok rusak']);
        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame(['awaiting'], OrderRefund::query()->where('order_id', $order->id)->pluck('status')->map(fn ($s) => $s->value ?? $s)->all());

        Livewire::actingAs($admin)
            ->test(OrderFinanceOpsPanel::class, ['order' => $order->refresh()])
            ->set('refundAmount', 88900)
            ->set('refundMethod', 'manual_bank_transfer')
            ->set('refundReference', 'TRF-1')
            ->set('refundReason', 'Dana dikembalikan')
            ->call('recordRefund');

        $refunds = OrderRefund::query()->where('order_id', $order->id)->get();
        $this->assertCount(1, $refunds, 'The ticket is the refund: no second row.');
        $this->assertSame('refunded', $refunds->first()->status->value ?? $refunds->first()->status);
        $this->assertSame(88900, (int) $refunds->first()->amount);
        $this->assertSame('TRF-1', $refunds->first()->reference);
        $this->assertSame(PaymentStatus::Refunded, $order->refresh()->payment_status);

        // The staff invoice shows the money returned once.
        $invoice = $this->actingAs($admin)->get(route('cpanel.orders.invoice', $order))->assertOk()->getContent();
        $text = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $invoice)));
        $this->assertStringContainsString('Total Refund Disetujui -Rp 88.900', (string) $text);
    }

    public function test_a_cancelled_paid_order_stays_on_the_dashboard_and_tells_the_buyer_until_it_is_refunded(): void
    {
        Http::preventStrayRequests();
        $admin = $this->admin();
        $order = $this->paidOrder(88900);
        $buyer = User::query()->findOrFail($order->customer_id);

        Livewire::actingAs($admin)
            ->test(OrderDetail::class, ['order' => $order])
            ->callAction('cancelOrder')
            ->assertNotified();

        Livewire::actingAs($admin)->test(OperationalAlerts::class)->assertSee('Dana pelanggan belum dikembalikan')->assertSee($order->number);
        $this->actingAs($buyer)->get(route('account.orders.show', $order))
            ->assertInertia(fn (Assert $page): Assert => $page->where('refundDue', 88900)->where('refundedTotal', 0));
        $this->assertStringContainsString('88.900 akan kami kembalikan', (string) data_get($buyer->notifications()->sole()->data, 'body'));

        resolve(RecordOrderRefund::class)->handle($order->refresh(), 30000, 'Sebagian dulu', $admin, reference: 'TRF-1');
        $this->actingAs($buyer)->get(route('account.orders.show', $order))
            ->assertInertia(fn (Assert $page): Assert => $page->where('refundDue', 58900)->where('refundedTotal', 30000));

        resolve(RecordOrderRefund::class)->handle($order->refresh(), 58900, 'Sisanya', $admin, reference: 'TRF-2');
        Livewire::actingAs($admin)->test(OperationalAlerts::class)->assertDontSee('Dana pelanggan belum dikembalikan');
        $this->actingAs($buyer)->get(route('account.orders.show', $order))
            ->assertInertia(fn (Assert $page): Assert => $page->where('refundDue', 0)->where('refundedTotal', 88900));
    }

    public function test_one_transfer_entered_twice_is_one_refund(): void
    {
        $admin = $this->admin();
        $order = $this->paidOrder(88900);
        $refund = static fn (int $amount, string $reference) => resolve(RecordOrderRefund::class)->handle($order->refresh(), $amount, 'Barang kurang', $admin, reference: $reference);

        $refund(20000, 'FT 123456');

        try {
            $refund(20000, 'ft123456');
            $this->fail('The same transfer was recorded twice.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('sudah dicatat', $e->getMessage());
        }

        $refund(20000, 'FT 999999');
        $this->assertSame(40000, (int) OrderRefund::query()->where('order_id', $order->id)->sum('amount'));
    }

    public function test_only_a_paid_or_cod_order_is_taken_into_process(): void
    {
        $admin = $this->admin();
        $order = $this->paidOrder(88900);

        $order->update(['status' => OrderStatus::New]);
        Livewire::actingAs($admin)->test(OrderDetail::class, ['order' => $order])->assertActionVisible('startProcessing');

        $order->update(['payment_status' => PaymentStatus::Pending]);
        Livewire::actingAs($admin)->test(OrderDetail::class, ['order' => $order])->assertActionHidden('startProcessing');

        $order->paymentMethod->update(['metadata' => ['payment_type' => 'cod']]);
        Livewire::actingAs($admin)->test(OrderDetail::class, ['order' => $order->fresh()])->assertActionVisible('startProcessing');
    }

    private function admin(): User
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }

    private function paidOrder(int $amount): Order
    {
        $method = PaymentMethod::factory()->create(['driver' => 'manual', 'is_enabled' => true]);

        return Order::factory()->create([
            'number' => 'ORD-QA-'.uniqid(),
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'price_amount' => $amount,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => 'unfulfilled',
            'payment_method_id' => $method->id,
        ]);
    }
}
