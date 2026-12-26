<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Actions\Orders\RecordOrderRefund;
use App\Actions\Orders\RemitCodOrder;
use App\Actions\Shipping\SyncOrderShippingFromShipments;
use App\Livewire\Shopper\Dashboard\OperationalAlerts;
use App\Livewire\Shopper\OrderFinanceOpsPanel;
use App\Livewire\Shopper\Pages\OrderDetail;
use App\Livewire\Shopper\SlideOvers\ShipmentAddEvent;
use App\Models\OrderNote;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\User;
use App\Support\OrderRefunds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShipmentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\OrderRefund;
use Shopper\Core\Models\OrderShipping;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Payment\Models\PaymentTransaction;
use Shopper\Shipping\Facades\Shipping;
use Spatie\Permission\Models\Role;
use Tests\Feature\Shipping\AcmeShippingDriver;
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
        $this->assertStringContainsString('Total Refund Disetujui -Rp88.900', (string) $text);
    }

    public function test_the_cancel_reason_is_what_staff_type_or_the_store_s_own_when_left_empty(): void
    {
        Http::preventStrayRequests();
        $admin = $this->admin();
        $typed = $this->paidOrder(88900);

        // The field opens empty: text already in it ran into what staff typed ("tokoStok rusak").
        Livewire::actingAs($admin)
            ->test(OrderDetail::class, ['order' => $typed])
            ->mountAction('cancelOrder')
            ->assertActionDataSet(['reason' => null])
            ->setActionData(['reason' => 'Stok rusak'])
            ->callMountedAction();
        $this->assertSame('Tiket refund otomatis pembatalan: Stok rusak', OrderRefund::query()->where('order_id', $typed->id)->sole()->reason);

        $empty = $this->paidOrder(50000);
        Livewire::actingAs($admin)->test(OrderDetail::class, ['order' => $empty])->callAction('cancelOrder');
        $this->assertSame('Tiket refund otomatis pembatalan: Dibatalkan oleh toko', OrderRefund::query()->where('order_id', $empty->id)->sole()->reason);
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

        // The rest of a partly refunded order still ships.
        $order->update(['payment_status' => PaymentStatus::PartiallyRefunded]);
        Livewire::actingAs($admin)->test(OrderDetail::class, ['order' => $order])->assertActionVisible('startProcessing');

        // A card authorized but not captured has paid nothing yet.
        foreach ([PaymentStatus::Pending, PaymentStatus::Authorized, PaymentStatus::Refunded] as $unpaid) {
            $order->update(['payment_status' => $unpaid]);
            Livewire::actingAs($admin)->test(OrderDetail::class, ['order' => $order])->assertActionHidden('startProcessing');
        }

        $order->update(['payment_status' => PaymentStatus::Pending]);

        $order->paymentMethod->update(['metadata' => ['payment_type' => 'cod']]);
        Livewire::actingAs($admin)->test(OrderDetail::class, ['order' => $order->fresh()])->assertActionVisible('startProcessing');
    }

    public function test_a_partly_refunded_gateway_order_is_cancelled_and_owes_the_rest(): void
    {
        Http::preventStrayRequests();
        $this->requireModules('Komerce');
        config(['komerce.payment_api_key' => 'test', 'komerce.payment_base_url' => 'https://payment.example.invalid', 'shopper.payment.drivers.komerce.enabled' => true]);
        $admin = $this->admin();
        $order = $this->paidOrder(88900);
        $order->paymentMethod->update(['driver' => 'komerce']);
        $order->forceFill(['metadata' => json_encode(['komerce' => ['payment_ref' => 'KP-1', 'provider' => 'payment_api', 'payment_type' => 'bank_transfer']])])->save();
        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'payment_method_id' => $order->payment_method_id,
            'driver' => 'komerce',
            'type' => 'capture',
            'status' => 'success',
            'amount' => 88900,
            'currency_code' => 'IDR',
            'reference' => 'KP-1',
        ]);
        resolve(RecordOrderRefund::class)->handle($order->refresh(), 30000, 'Sebagian', $admin, reference: 'TRF-1');

        Livewire::actingAs($admin)->test(OrderDetail::class, ['order' => $order->refresh()])->callAction('cancelOrder');

        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame(58900, (int) OrderRefund::query()->where('order_id', $order->id)->where('status', 'awaiting')->sole()->amount);
    }

    public function test_archiving_a_cancelled_order_does_not_forget_what_it_owes(): void
    {
        Http::preventStrayRequests();
        $admin = $this->admin();
        $order = $this->paidOrder(88900);
        Livewire::actingAs($admin)->test(OrderDetail::class, ['order' => $order])->callAction('cancelOrder');
        resolve(RecordOrderRefund::class)->handle($order->refresh(), 30000, 'Sebagian', $admin, reference: 'TRF-1');

        Livewire::actingAs($admin)->test(OrderDetail::class, ['order' => $order->refresh()])->callAction('archive');

        $this->assertSame(OrderStatus::Archived, $order->refresh()->status);
        $this->assertSame(58900, OrderRefunds::owed($order));
        Livewire::actingAs($admin)->test(OperationalAlerts::class)->assertSee('Dana pelanggan belum dikembalikan')->assertSee($order->number);

        resolve(RecordOrderRefund::class)->handle($order, 58900, 'Sisanya', $admin, reference: 'TRF-2');
        Livewire::actingAs($admin)->test(OperationalAlerts::class)->assertDontSee('Dana pelanggan belum dikembalikan');
    }

    public function test_archiving_an_open_order_names_the_staff_member_who_ended_it(): void
    {
        Http::preventStrayRequests();
        $admin = $this->admin();
        $order = $this->paidOrder(88900);
        $order->update(['payment_status' => PaymentStatus::Pending, 'status' => OrderStatus::New]);

        Livewire::actingAs($admin)->test(OrderDetail::class, ['order' => $order])->callAction('archive');

        $this->assertSame($admin->id, (int) OrderNote::query()->where('order_id', $order->id)->where('body', 'like', 'Pesanan dibatalkan:%')->sole()->user_id);
    }

    /** @return array<string, array{0: bool}> */
    public static function parcelsHandedOver(): array
    {
        return ['a Shopper row from before warehouse parcels' => [true], 'a resi staff typed in' => [false]];
    }

    #[DataProvider('parcelsHandedOver')]
    public function test_a_parcel_handed_to_a_courier_by_hand_asks_before_the_cancel(bool $legacy): void
    {
        Http::preventStrayRequests();
        $admin = $this->admin();
        $order = $this->paidOrder(88900);

        if ($legacy) {
            OrderShipping::query()->create(['order_id' => $order->id, 'carrier_id' => Carrier::factory()->create(['driver' => 'manual'])->id, 'tracking_number' => 'A12345', 'status' => 'in_transit']);
        } else {
            OrderShipment::query()->create(['order_id' => $order->id, 'inventory_id' => Inventory::factory()->create()->id, 'status' => 'labeled', 'awb' => 'A12345', 'cost' => 9000]);
        }

        Livewire::actingAs($admin)
            ->test(OrderDetail::class, ['order' => $order])
            ->callAction('cancelOrder')
            ->assertHasActionErrors(['parcel_with_courier']);
        $this->assertSame(OrderStatus::Processing, $order->refresh()->status);

        Livewire::actingAs($admin)
            ->test(OrderDetail::class, ['order' => $order])
            ->callAction('cancelOrder', data: ['parcel_with_courier' => true]);
        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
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

    public function test_an_archived_cancellation_is_not_an_overdue_shipment(): void
    {
        Http::preventStrayRequests();
        $admin = $this->admin();
        $order = $this->paidOrder(88900);
        $order->forceFill(['paid_at' => now()->subDays(2)])->save();
        Livewire::actingAs($admin)->test(OrderDetail::class, ['order' => $order])->callAction('cancelOrder');
        resolve(RecordOrderRefund::class)->handle($order->refresh(), 30000, 'Sebagian', $admin, reference: 'TRF-1');
        Livewire::actingAs($admin)->test(OrderDetail::class, ['order' => $order->refresh()])->callAction('archive');
        $this->assertSame(OrderStatus::Archived, $order->refresh()->status);
        $this->assertSame(58900, OrderRefunds::owed($order));
        Livewire::actingAs($admin)->test(OperationalAlerts::class)->assertViewHas('overdueShipments', 0);
    }

    public function test_a_cancelled_order_whose_parcel_arrived_anyway_still_owes_the_refund(): void
    {
        Http::preventStrayRequests();
        $admin = $this->admin();
        $order = $this->paidOrder(88900);
        $buyer = User::findOrFail($order->customer_id);
        $shipment = OrderShipment::query()->create(['order_id' => $order->id, 'inventory_id' => Inventory::factory()->create()->id, 'status' => 'in_transit', 'awb' => 'A12345', 'cost' => 9000, 'driver' => 'manual']);
        resolve(RecordOrderRefund::class)->handle($order->refresh(), 30000, 'Sebagian', $admin, reference: 'TRF-1');
        Livewire::actingAs($admin)->test(OrderDetail::class, ['order' => $order->refresh()])->callAction('cancelOrder', data: ['parcel_with_courier' => true]);
        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $shipment->refresh()->forceFill(['status' => 'delivered'])->save();
        resolve(SyncOrderShippingFromShipments::class)->handle($order);
        $this->assertSame(ShippingStatus::Delivered, $order->refresh()->shipping_status);
        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertSame(58900, OrderRefunds::owed($order));
        $this->actingAs($buyer)->post(route('account.orders.confirm-received', $order))->assertSessionHasErrors('received');
        $order->refresh();
        $this->assertSame(['cancelled', 58900], [$order->status->value, OrderRefunds::owed($order)]);
    }

    public function test_a_partly_refunded_order_shipped_by_hand_is_completed(): void
    {
        Http::preventStrayRequests();
        $admin = $this->admin();
        $order = $this->paidOrder(88900);
        Livewire::actingAs($admin)->test(OrderDetail::class, ['order' => $order])->assertActionVisible('markComplete');
        resolve(RecordOrderRefund::class)->handle($order->refresh(), 30000, 'Sebagian', $admin, reference: 'TRF-1');
        Livewire::actingAs($admin)->test(OrderDetail::class, ['order' => $order->refresh()])->assertActionVisible('markComplete');
    }

    public function test_a_manual_delivery_completes_a_partly_refunded_cod_order(): void
    {
        Http::preventStrayRequests();
        $admin = $this->admin();
        $order = $this->paidOrder(88900);
        $order->paymentMethod->update(['slug' => 'cod', 'metadata' => ['payment_type' => 'cod']]);
        $order->forceFill(['payment_status' => PaymentStatus::Pending, 'shipping_status' => 'shipped'])->save();
        resolve(RemitCodOrder::class)->handle($order->fresh(), $admin, 'COD-123456');
        resolve(RecordOrderRefund::class)->handle($order->refresh(), 30000, 'Sebagian', $admin, reference: 'TRF-1');
        $shipping = OrderShipping::factory()->create(['order_id' => $order->id, 'tracking_number' => 'RESI-MANUAL-1', 'status' => ShipmentStatus::OutForDelivery]);
        Livewire::actingAs($admin)->test(ShipmentAddEvent::class, ['shipment' => $shipping])
            ->set('data.status', ShipmentStatus::Delivered->value)
            ->set('data.occurred_at', now()->toDateTimeString())->call('save')->assertHasNoErrors();
        $this->assertSame(ShipmentStatus::Delivered, $shipping->fresh()->status);
        $this->assertSame(OrderStatus::Completed, $order->refresh()->status);
    }

    public function test_opening_a_partly_refunded_order_books_no_courier(): void
    {
        require_once base_path('tests/Feature/Shipping/ProviderDriverPipelineTest.php');
        Http::preventStrayRequests();
        $acme = new AcmeShippingDriver;
        Shipping::extend('acme', static fn () => $acme);
        config(['shopper.shipping.drivers.acme.enabled' => true, 'shopper.shipping.provider' => 'acme']);
        $admin = $this->admin();
        $order = $this->paidOrder(100000);
        $order->forceFill(['metadata' => json_encode(['shipping' => ['courier_code' => 'acme', 'service_code' => 'REG']])])->save();
        Inventory::factory()->create(['is_default' => true]);
        $product = Product::factory()->standard()->create();
        OrderItem::query()->create(['order_id' => $order->id, 'name' => 'Widget', 'sku' => 'WIDGET', 'product_type' => $product->getMorphClass(), 'product_id' => $product->id, 'quantity' => 2, 'unit_price_amount' => 50000]);
        resolve(RecordOrderRefund::class)->handle($order->refresh(), 50000, '1x Widget stok habis', $admin, reference: 'TRF-1');
        $this->assertSame(0, OrderShipment::count());
        $this->actingAs($admin);

        // The observer leaves the suite's own parcels alone.
        $this->app['env'] = 'local';

        try {
            $this->get(route('shopper.orders.detail', $order))->assertOk();
        } finally {
            $this->app['env'] = 'testing';
        }
        $shipment = OrderShipment::sole();
        $this->assertSame(2, (int) $shipment->lines->sole()->qty);
        $this->assertNull($shipment->awb);
        $this->assertSame([], $acme->fulfilled);
    }
}
