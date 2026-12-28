<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Http\Controllers\Cpanel\WarehouseDocsController;
use App\Livewire\Shopper\OrderPaymentTransactions;
use App\Livewire\Shopper\Pages\OrderDetail;
use App\Livewire\Shopper\Pages\OrderIndex;
use App\Models\OrderShipment;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Payment\Models\PaymentTransaction;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The admin's order pages offer only what applies, and say what is so. */
final class OrderPagesShowWhatAppliesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->configureShopperCpanel();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $this->actingAs(User::factory()->create()->assignRole(config('shopper.admin.roles.admin')));
    }

    public function test_an_order_with_nothing_left_to_do_offers_no_action(): void
    {
        $order = $this->paidOrder(['status' => OrderStatus::Cancelled, 'payment_status' => PaymentStatus::Refunded, 'cancelled_at' => now()]);

        Livewire::test(OrderDetail::class, ['order' => $order])->assertDontSee(__('shopper::forms.actions.more_actions'));
        Livewire::test(OrderDetail::class, ['order' => $this->paidOrder()])
            ->assertSee(__('shopper::forms.actions.more_actions'))
            ->assertDontSee(__('shopper::forms.actions.archive'));
    }

    public function test_the_order_date_is_written_day_first(): void
    {
        $order = $this->paidOrder(['created_at' => '2026-12-17 10:00:00']);
        OrderItem::factory()->create(['order_id' => $order->id]);

        Livewire::test(OrderDetail::class, ['order' => $order])->assertSee('17 Des 2026')->assertDontSee('Des 17, 2026');
        Livewire::test(OrderIndex::class)->assertSee('17 Des 2026')->assertDontSee('Des 17, 2026');
    }

    public function test_the_cancel_notice_says_what_is_not_settled_yet(): void
    {
        $order = $this->paidOrder();
        OrderShipment::query()->create([
            'order_id' => $order->id, 'inventory_id' => Inventory::factory()->create()->id, 'status' => 'labeled', 'awb' => 'A12345', 'cost' => 9000,
        ]);

        Livewire::test(OrderDetail::class, ['order' => $order])
            ->callAction('cancelOrder', data: ['parcel_with_courier' => true])
            ->assertNotified(Notification::make()
                ->title('Pesanan dibatalkan')
                ->body('Paketnya belum batal di kurir atau penyedia pengiriman. Cek catatan pesanan sebelum barangnya masuk stok lagi. Kembalikan '.shopper_money_format(88900, 'IDR').' ke pelanggan, lalu catat di Buku Besar Refund.')
                ->success());
    }

    public function test_a_search_without_a_match_is_not_a_store_without_orders(): void
    {
        Livewire::test(OrderIndex::class)->assertSee(__('shopper::pages/orders.title'));

        OrderItem::factory()->create(['order_id' => $this->paidOrder()->id]);
        Livewire::test(OrderIndex::class)
            ->searchTable('tidak-ada-yang-begini')
            ->assertSee('Ubah kata pencarian atau filternya.')
            ->assertDontSee(__('shopper::pages/orders.title'));
        Livewire::test(OrderIndex::class)
            ->set('activeTab', 'archived')
            ->assertSee('Tab ini masih kosong.')
            ->assertDontSee(__('shopper::pages/orders.title'));
    }

    public function test_staff_are_told_which_orders_had_no_label_to_print(): void
    {
        $ready = $this->paidOrder(['number' => 'ORD-SIAP']);
        OrderShipment::query()->create([
            'order_id' => $ready->id, 'inventory_id' => Inventory::factory()->create()->id, 'driver' => 'manual', 'status' => 'labeled', 'awb' => 'A12345', 'cost' => 9000,
        ]);
        $without = $this->paidOrder(['number' => 'ORD-BELUM']);
        OrderItem::factory()->create(['order_id' => $ready->id]);
        OrderItem::factory()->create(['order_id' => $without->id]);

        Livewire::test(OrderIndex::class)
            ->callTableBulkAction('print_bulk_labels', [$ready, $without])
            ->assertNotified('1 pesanan tidak ikut dicetak karena resinya belum ada.');
        Livewire::test(OrderIndex::class)
            ->callTableBulkAction('print_bulk_labels', [$without])
            ->assertNotified('Tidak ada stiker yang bisa dicetak.');
    }

    public function test_a_selection_too_large_for_one_document_is_refused_whole(): void
    {
        $orders = Order::factory()->count(WarehouseDocsController::MAX_ORDERS + 1)->create(['currency_code' => 'IDR']);
        $orders->each(static fn (Order $order) => OrderItem::factory()->create(['order_id' => $order->id]));

        foreach (['print_bulk_labels', 'print_pick_list'] as $print) {
            Livewire::test(OrderIndex::class)
                ->callTableBulkAction($print, $orders)
                ->assertNoRedirect()
                ->assertNotified('Paling banyak 100 pesanan sekali cetak.');
        }

        foreach (['pick-list', 'bulk-labels'] as $document) {
            $this->get(route("shopper.orders.warehouse.{$document}", ['orders' => $orders->pluck('id')->implode(',')]))->assertStatus(422);
        }
    }

    public function test_payment_records_read_in_indonesian(): void
    {
        $order = $this->paidOrder();
        PaymentTransaction::query()->create([
            'order_id' => $order->id, 'payment_method_id' => $order->payment_method_id, 'driver' => 'manual', 'type' => 'capture', 'status' => 'success',
            'amount' => 88900, 'currency_code' => 'IDR', 'reference' => 'TRF-1',
        ]);

        Livewire::test(OrderPaymentTransactions::class, ['order' => $order])
            ->assertSee('Dana diterima')
            ->assertSee('Berhasil')
            ->assertDontSee('CAPTURE');
    }

    /** @param  array<string, mixed>  $order */
    private function paidOrder(array $order = []): Order
    {
        return Order::factory()->create([
            'number' => 'ORD-QA-'.uniqid(),
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'price_amount' => 88900,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => 'unfulfilled',
            'payment_method_id' => PaymentMethod::factory()->create(['driver' => 'manual', 'is_enabled' => true])->id,
            ...$order,
        ]);
    }
}
