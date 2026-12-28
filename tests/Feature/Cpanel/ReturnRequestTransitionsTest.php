<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Actions\Cpanel\ProcessReturnRequest;
use App\Actions\Orders\RecordOrderRefund;
use App\Livewire\Shopper\Dashboard\OperationalAlerts;
use App\Livewire\Shopper\OrderFinanceOpsPanel;
use App\Livewire\Shopper\Pages\OrderReturns;
use App\Models\OrderReturnRequest;
use App\Models\User;
use App\Support\OrderRefunds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\OrderRefund;
use Shopper\Core\Models\Product;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A-CP-03: a return moves forward only. Requested is approved or rejected,
 * an approved return is restocked. A restocked return was "rejected" from a
 * stale order page while its goods were back on sale, then approved again.
 */
final class ReturnRequestTransitionsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string}> */
    public static function refusedMoves(): array
    {
        return [
            'reject a restocked return' => [OrderReturnRequest::STATUS_RESTOCKED, 'reject'],
            'approve a restocked return' => [OrderReturnRequest::STATUS_RESTOCKED, 'approve'],
            'approve a rejected return' => [OrderReturnRequest::STATUS_REJECTED, 'approve'],
            'reject an approved return' => [OrderReturnRequest::STATUS_APPROVED, 'reject'],
            'approve an approved return' => [OrderReturnRequest::STATUS_APPROVED, 'approve'],
            'restock a requested return' => [OrderReturnRequest::STATUS_REQUESTED, 'restock'],
            'restock a rejected return' => [OrderReturnRequest::STATUS_REJECTED, 'restock'],
        ];
    }

    #[DataProvider('refusedMoves')]
    public function test_a_return_does_not_move_backwards_or_skip_review(string $from, string $move): void
    {
        [$return, $product, $inventory] = $this->returnRequest($from);
        $staff = User::factory()->create();
        $ops = resolve(ProcessReturnRequest::class);

        $refused = false;

        try {
            match ($move) {
                'approve' => $ops->approve($return, $staff),
                'reject' => $ops->reject($return, $staff, 'Ditolak oleh CS.'),
                'restock' => $ops->restock($return, $staff, $inventory->id),
            };
        } catch (RuntimeException) {
            $refused = true;
        }

        $this->assertTrue($refused, "{$move} was allowed on a {$from} return.");
        $this->assertSame($from, $return->fresh()->status);
        $this->assertSame(5, $product->stockInventory($inventory->id));
    }

    public function test_stale_order_page_cannot_reject_a_restocked_return(): void
    {
        [$return, , $inventory] = $this->returnRequest(OrderReturnRequest::STATUS_APPROVED);
        $admin = $this->admin();

        $panel = Livewire::actingAs($admin)->test(OrderFinanceOpsPanel::class, ['order' => $return->order]);
        resolve(ProcessReturnRequest::class)->restock($return, $admin, $inventory->id);

        $panel->set("returnRejectReasons.{$return->id}", 'Segel produk sudah dibuka.')
            ->call('rejectReturn', $return->id)
            ->assertNotified('Gagal memproses retur.');

        $fresh = $return->fresh();
        $this->assertSame(OrderReturnRequest::STATUS_RESTOCKED, $fresh->status);
        $this->assertNotNull($fresh->restocked_at);
    }

    public function test_returns_queue_has_no_endpoints_outside_its_table_actions(): void
    {
        [$return] = $this->returnRequest(OrderReturnRequest::STATUS_RESTOCKED);
        $queue = Livewire::actingAs($this->admin())->test(OrderReturns::class);

        foreach (['approve', 'reject', 'restock'] as $method) {
            $missing = false;

            try {
                $queue->call($method, $return->id);
            } catch (MethodNotFoundException) {
                $missing = true;
            }

            $this->assertTrue($missing, "The returns queue still exposes {$method}().");
        }

        $this->assertSame(OrderReturnRequest::STATUS_RESTOCKED, $return->fresh()->status);
    }

    public function test_requested_return_is_approved_then_restocked_once(): void
    {
        [$return, $product, $inventory] = $this->returnRequest(OrderReturnRequest::STATUS_REQUESTED);
        $staff = User::factory()->create();
        $ops = resolve(ProcessReturnRequest::class);

        $ops->approve($return, $staff, 'Kirim balik ke gudang');
        $ops->restock($return, $staff, $inventory->id);
        $ops->restock($return, $staff, $inventory->id);

        $this->assertSame(OrderReturnRequest::STATUS_RESTOCKED, $return->fresh()->status);
        $this->assertSame(7, $product->stockInventory($inventory->id));
    }

    /** The refund of a restocked return had no form: it was recorded on the order and the return never settled. */
    public function test_staff_record_the_refund_of_a_restocked_return_in_the_returns_queue(): void
    {
        [$return] = $this->returnRequest(OrderReturnRequest::STATUS_RESTOCKED);
        $admin = $this->admin();
        Livewire::actingAs($admin)->test(OperationalAlerts::class)->assertSee('1 retur sudah diterima tanpa catatan refund');

        Livewire::actingAs($admin)->test(OrderReturns::class)
            ->set('statusFilter', 'all')
            ->mountTableAction('refundReturn', $return)
            ->assertTableActionDataSet(['amount' => 200000])
            ->setTableActionData(['amount' => 150000, 'reference' => 'TRF-RMA-1'])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertSame(OrderReturnRequest::STATUS_REFUNDED, $return->fresh()->status);
        $refund = OrderRefund::query()->sole();
        $this->assertSame([$return->id, 150000, 'TRF-RMA-1'], [(int) $refund->return_request_id, (int) $refund->amount, $refund->reference]);
        $this->assertSame(PaymentStatus::PartiallyRefunded, $return->order->fresh()->payment_status);
        Livewire::actingAs($admin)->test(OperationalAlerts::class)->assertDontSee('Dana pelanggan belum dikembalikan');
    }

    /** "150.000" is how staff write it; read as a number it was a refund of Rp 150. */
    public function test_refund_amounts_typed_with_a_thousands_dot_are_whole_rupiah(): void
    {
        [$return] = $this->returnRequest(OrderReturnRequest::STATUS_RESTOCKED);
        $admin = $this->admin();

        // An amount that is no whole rupiah is refused, not cut to another one.
        foreach (['12.34', '150000,5', '-20.000'] as $typed) {
            Livewire::actingAs($admin)->test(OrderReturns::class)
                ->set('statusFilter', 'all')
                ->callTableAction('refundReturn', $return, data: ['amount' => $typed, 'reference' => 'TRF-RMA-1'])
                ->assertHasTableActionErrors(['amount']);
            Livewire::actingAs($admin)->test(OrderFinanceOpsPanel::class, ['order' => $return->order->fresh()])
                ->set('refundAmount', $typed)->set('refundReference', 'TRF-2')->set('refundReason', 'Ongkir')->call('recordRefund')
                ->assertHasErrors('refundAmount');
        }
        $this->assertSame(0, OrderRefunds::of($return->order));

        Livewire::actingAs($admin)->test(OrderReturns::class)
            ->set('statusFilter', 'all')
            ->callTableAction('refundReturn', $return, data: ['amount' => '150.000', 'reference' => 'TRF-RMA-1'])
            ->assertHasNoTableActionErrors();
        $this->assertSame(150000, OrderRefunds::of($return->order));

        Livewire::actingAs($admin)->test(OrderFinanceOpsPanel::class, ['order' => $return->order->fresh()])
            ->set('refundAmount', '20.000')->set('refundMethod', 'manual_bank_transfer')->set('refundReference', 'TRF-2')
            ->set('refundReason', 'Ongkir')->call('recordRefund')
            ->assertHasNoErrors();
        $this->assertSame(170000, OrderRefunds::of($return->order));
    }

    /** The panel shows and reads an amount as every other money field does: 12.50 dollars, not 1250. */
    public function test_a_refund_in_a_currency_with_cents_is_typed_in_whole_units(): void
    {
        [$return] = $this->returnRequest(OrderReturnRequest::STATUS_RESTOCKED);
        $return->order->forceFill(['currency_code' => 'USD'])->save();

        Livewire::actingAs($this->admin())->test(OrderFinanceOpsPanel::class, ['order' => $return->order->fresh()])
            ->assertSet('refundAmount', number_format($return->order->price_amount / 100, 2, '.', ''))
            ->set('refundAmount', '12.5')->set('refundReference', 'TRF-2')->set('refundReason', 'Ongkir')->call('recordRefund')
            ->assertHasNoErrors();
        $this->assertSame(1250, OrderRefunds::of($return->order));
    }

    public function test_a_refund_already_recorded_on_the_order_settles_its_return_once(): void
    {
        [$return] = $this->returnRequest(OrderReturnRequest::STATUS_RESTOCKED);
        [$other] = $this->returnRequest(OrderReturnRequest::STATUS_RESTOCKED);
        $admin = $this->admin();
        $refund = resolve(RecordOrderRefund::class)->handle($return->order, 150000, 'Retur', $admin, reference: 'TRF-1');

        Livewire::actingAs($admin)->test(OrderReturns::class)
            ->set('statusFilter', 'all')
            ->callTableAction('refundReturn', $return, data: ['recorded_refund_id' => $refund->id])
            ->assertHasNoTableActionErrors();

        $this->assertSame(OrderReturnRequest::STATUS_REFUNDED, $return->fresh()->status);
        $this->assertSame($return->id, (int) $refund->fresh()->return_request_id);
        $this->assertSame(150000, (int) OrderRefund::query()->where('order_id', $return->order_id)->sum('amount'), 'No second payout was recorded.');

        $this->expectException(RuntimeException::class);
        resolve(ProcessReturnRequest::class)->settleWith($other, $refund, $admin);
    }

    public function test_a_transfer_tied_to_a_return_is_not_recorded_again_on_the_order(): void
    {
        [$return] = $this->returnRequest(OrderReturnRequest::STATUS_RESTOCKED);
        $second = $return->replicate();
        $second->save();
        $admin = $this->admin();
        $order = Order::query()->findOrFail($return->order_id);
        $record = static fn (?int $returnId = null) => resolve(RecordOrderRefund::class)
            ->handle($order->refresh(), 50000, 'Retur', $admin, reference: 'FT 12345', returnRequestId: $returnId);
        resolve(ProcessReturnRequest::class)->settleWith($return, $record(), $admin);

        try {
            $record();
            $this->fail('One transfer was recorded twice.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('sudah dicatat', $e->getMessage());
        }

        // One transfer may pay out two returns, each its own part.
        $record($second->id);
        $this->assertSame(100000, (int) OrderRefund::query()->where('order_id', $order->id)->sum('amount'));
    }

    /** @return array{OrderReturnRequest, Product, Inventory} */
    private function returnRequest(string $status): array
    {
        $inventory = Inventory::factory()->create(['is_default' => true]);
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $product->mutateStock($inventory->id, 5);

        $order = Order::factory()->create([
            'number' => 'ORD-RMA-'.uniqid(),
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'price_amount' => 200000,
            'status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Delivered,
        ]);
        $item = OrderItem::query()->create([
            'order_id' => $order->id,
            'product_type' => $product->getMorphClass(),
            'product_id' => $product->id,
            'name' => $product->name,
            'sku' => 'RMA-T-1',
            'quantity' => 2,
            'unit_price_amount' => 100000,
        ]);

        $return = OrderReturnRequest::query()->create([
            'order_id' => $order->id,
            'user_id' => $order->customer_id,
            'status' => $status,
            'reason' => 'damaged',
            'items' => [['order_item_id' => $item->id, 'qty' => 2]],
            'restocked_at' => $status === OrderReturnRequest::STATUS_RESTOCKED ? now() : null,
        ]);

        return [$return, $product, $inventory];
    }

    private function admin(): User
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }

    public function test_one_transfer_for_two_returns_is_not_recorded_again_as_their_sum(): void
    {
        Http::preventStrayRequests();
        [$return] = $this->returnRequest(OrderReturnRequest::STATUS_RESTOCKED);
        $return->update(['items' => [['order_item_id' => $return->items[0]['order_item_id'], 'qty' => 1]]]);
        $second = $return->replicate();
        $second->save();
        $order = Order::findOrFail($return->order_id);
        $admin = $this->admin();
        $process = resolve(ProcessReturnRequest::class);
        $process->refund($return, $admin, 50000, reference: 'FT12345');
        $process->refund($second, $admin, 50000, reference: 'FT12345');
        $this->assertSame(100000, OrderRefunds::of($order));
        Livewire::actingAs($admin)->test(OrderFinanceOpsPanel::class, ['order' => $order->refresh()])
            ->set('refundAmount', 100000)->set('refundMethod', 'manual_bank_transfer')->set('refundReference', 'FT12345')
            ->set('refundReason', 'Retur')->call('recordRefund');
        $this->assertSame(100000, OrderRefunds::of($order));
    }
}
