<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Addons\Store\OceanMallStoreAddon;
use App\Integrations\Komerce\KomerceAddon;
use App\Integrations\Komerce\Livewire\KomerceOrderShipping;
use App\Livewire\Shopper\OrderAllocationOverride;
use App\Livewire\Shopper\OrderCustomer;
use App\Livewire\Shopper\OrderFinanceOpsPanel;
use App\Livewire\Shopper\OrderFulfillment;
use App\Livewire\Shopper\OrderPaymentTransactions;
use App\Livewire\Shopper\OrderSummary;
use App\Livewire\Shopper\Pages\OrderDetail;
use App\Livewire\Shopper\Pages\OrderIndex;
use App\Models\OrderShipment;
use App\Models\OrderShipmentLine;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use RuntimeException;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Enum\FulfillmentStatus;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Events\Orders\OrderCancelled;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderAddress;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Facades\Shopper;
use Shopper\Payment\Facades\Payment;
use Shopper\Payment\Models\PaymentTransaction;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CpanelOrderDetailTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $this->configureShopperCpanel();

        $admin = User::factory()->create();
        Role::query()->firstOrCreate([
            'name' => config('shopper.admin.roles.admin'),
            'guard_name' => 'web',
        ]);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }

    private function orderAddress(string $street): OrderAddress
    {
        return OrderAddress::query()->create([
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
            'street_address' => $street,
            'postal_code' => '10110',
            'city' => 'Jakarta',
            'phone' => '081234567890',
        ]);
    }

    public function test_admin_path_is_not_a_backoffice_route(): void
    {
        $admin = $this->admin();
        $order = Order::factory()->create([
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ]);

        $this->actingAs($admin)
            ->get('/admin/orders/'.$order->id)
            ->assertNotFound();
    }

    public function test_a_cancelled_order_shows_no_fulfilment_badge_on_its_items(): void
    {
        $admin = $this->admin();
        $order = $this->orderWithShipment();
        OrderItem::factory()->create(['order_id' => $order->id]);
        $badge = FulfillmentStatus::Pending->getLabel();

        Livewire::actingAs($admin)->test('shopper-order-items', ['order' => $order])->assertSee($badge);

        $order->update(['status' => OrderStatus::Cancelled]);
        Livewire::actingAs($admin)->test('shopper-order-items', ['order' => $order->refresh()])->assertDontSee($badge);
    }

    public function test_keyless_order_detail_shows_store_cards_without_komerce_ui(): void
    {
        $this->requireModules('Komerce');

        $admin = $this->admin();
        $order = $this->orderWithShipment();

        $this->actingAs($admin)
            ->get(route('shopper.orders.detail', $order))
            ->assertOk()
            ->assertDontSee('Pengiriman RajaOngkir / Komerce', false)
            ->assertDontSee('Integrasi Komerce belum aktif', false)
            ->assertDontSee('Sinkronkan Bayar', false)
            ->assertSeeLivewire(OrderFulfillment::class)
            ->assertSeeLivewire(OrderSummary::class)
            ->assertSeeLivewire(OrderCustomer::class);

        $this->assertFalse((new KomerceAddon)->isEnabled(), 'No Komerce key: the komerce addon stays off.');
        $this->assertTrue(Shopper::hasAddon(OceanMallStoreAddon::ID));
    }

    public function test_order_detail_shows_komerce_panel_for_komerce_fulfilled_orders(): void
    {
        $this->requireModules('Komerce');

        config()->set('komerce.shipping_delivery_api_key', 'test-delivery-key');
        config()->set('komerce.rajaongkir.delivery_base_url', 'https://delivery.example.invalid');
        $this->registerKomerceAddon();
        $admin = $this->admin();
        $order = $this->orderWithShipment();

        $this->assertSame('komerce', Payment::driver('komerce')->code());

        $this->actingAs($admin)
            ->get(route('shopper.orders.detail', $order))
            ->assertOk()
            ->assertSee('Pengiriman RajaOngkir / Komerce', false)
            ->assertSee('QRIS Komerce', false)
            ->assertDontSee('Integrasi Komerce belum aktif', false)
            ->assertSeeLivewire(OrderFulfillment::class)
            ->assertSeeLivewire(OrderSummary::class)
            ->assertSeeLivewire(OrderCustomer::class);

        Livewire::actingAs($admin)
            ->test(KomerceOrderShipping::class, ['order' => $order])
            ->assertSee('Gudang Jakarta');
    }

    public function test_komerce_panel_skips_orders_shipped_with_a_manual_carrier(): void
    {
        $this->requireModules('Komerce');

        config()->set('komerce.shipping_delivery_api_key', 'test-delivery-key');
        config()->set('komerce.rajaongkir.delivery_base_url', 'https://delivery.example.invalid');
        $this->registerKomerceAddon();
        $admin = $this->admin();
        $order = $this->orderWithShipment(['driver' => 'manual']);

        $this->actingAs($admin)
            ->get(route('shopper.orders.detail', $order))
            ->assertOk()
            ->assertDontSee('Pengiriman RajaOngkir / Komerce', false);
    }

    public function test_komerce_panel_shows_on_the_starter_plan_for_rajaongkir_quoted_orders(): void
    {
        $this->requireModules('Komerce');

        // Production today: Shipping Cost only, no Shipping Delivery API.
        config()->set('komerce.shipping_cost_api_key', 'test-cost-key');
        config()->set('komerce.rajaongkir.cost_base_url', 'https://shipping.example.invalid');
        $this->registerKomerceAddon();
        $admin = $this->admin();
        $order = $this->orderWithShipment(['driver' => 'rajaongkir', 'awb' => 'JNE-MANUAL-1']);

        $this->assertTrue(KomerceAddon::rendersFor($order));

        $this->actingAs($admin)
            ->get(route('shopper.orders.detail', $order))
            ->assertOk()
            ->assertSee('Pengiriman RajaOngkir / Komerce', false)
            ->assertSee('Resi Manual Terbit', false)
            ->assertSee('Cetak Semua Stiker Resi', false)
            ->assertSee('Cetak Stiker Resi', false)
            ->assertDontSee('Sebagian Terdaftar', false)
            ->assertDontSee('Belum Terdaftar', false)
            ->assertDontSee('ID Order Komerce', false)
            // Delivery-only actions stay hidden without the Delivery API.
            ->assertDontSee('wire:click="processAllDeliveryOrders"', false);
    }

    public function test_order_customer_keeps_shoppers_shipping_address_without_a_provider_panel(): void
    {
        $admin = $this->admin();
        $address = $this->orderAddress('Jl. Merdeka 1');
        $order = Order::factory()->create([
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'shipping_address_id' => $address->id,
            'billing_address_id' => $address->id,
        ]);

        Livewire::actingAs($admin)
            ->test(OrderCustomer::class, ['order' => $order])
            ->assertSee(__('shopper::pages/orders.customer_infos'), false)
            ->assertSee(__('shopper::pages/customers.addresses.shipping'), false)
            ->assertSee('Jl. Merdeka 1', false);
    }

    public function test_order_customer_hides_shipping_address_and_identical_billing_under_the_komerce_panel(): void
    {
        $this->requireModules('Komerce');

        config()->set('komerce.shipping_delivery_api_key', 'test-delivery-key');
        $this->registerKomerceAddon();
        $admin = $this->admin();
        $address = $this->orderAddress('Jl. Merdeka 1');
        $order = $this->orderWithShipment([], [
            'shipping_address_id' => $address->id,
            'billing_address_id' => $address->id,
        ]);

        Livewire::actingAs($admin)
            ->test(OrderCustomer::class, ['order' => $order])
            ->assertSee(__('shopper::pages/orders.customer_infos'), false)
            ->assertDontSee(__('shopper::pages/customers.addresses.shipping'), false)
            ->assertDontSee(__('shopper::pages/customers.addresses.billing'), false)
            ->assertDontSee(__('shopper::words.same_address'), false)
            ->assertDontSee('Jl. Merdeka 1', false);
    }

    public function test_order_customer_shows_billing_address_when_it_differs_under_the_komerce_panel(): void
    {
        $this->requireModules('Komerce');

        config()->set('komerce.shipping_delivery_api_key', 'test-delivery-key');
        $this->registerKomerceAddon();
        $admin = $this->admin();
        $order = $this->orderWithShipment([], [
            'shipping_address_id' => $this->orderAddress('Jl. Merdeka 1')->id,
            'billing_address_id' => $this->orderAddress('Jl. Kantor 9')->id,
        ]);

        Livewire::actingAs($admin)
            ->test(OrderCustomer::class, ['order' => $order])
            ->assertDontSee(__('shopper::pages/customers.addresses.shipping'), false)
            ->assertDontSee('Jl. Merdeka 1', false)
            ->assertSee(__('shopper::pages/customers.addresses.billing'), false)
            ->assertSee('Jl. Kantor 9', false);
    }

    /**
     * @param  array<string, mixed>  $shipment
     * @param  array<string, mixed>  $order
     */
    private function orderWithShipment(array $shipment = [], array $order = []): Order
    {
        $paymentMethod = PaymentMethod::factory()->create([
            'title' => 'QRIS Komerce',
            'slug' => 'komerce-qris',
            'driver' => 'komerce',
            'is_enabled' => true,
        ]);
        $model = Order::factory()->create([
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'payment_method_id' => $paymentMethod->id,
            ...$order,
        ]);
        $inventory = Inventory::factory()->create([
            'name' => 'Gudang Jakarta',
            'shipping_origins' => ['komerce' => '17248'],
        ]);
        OrderShipment::query()->create([
            'order_id' => $model->id,
            'inventory_id' => $inventory->id,
            'carrier_code' => 'jne',
            'service_code' => 'REG',
            'cost' => 12000,
            'currency_code' => 'IDR',
            'status' => 'pending',
            ...$shipment,
        ]);

        return $model;
    }

    public function test_non_admin_cannot_print_fulfillment_label(): void
    {
        $this->configureShopperCpanel();
        $user = User::factory()->create();
        $order = Order::factory()->create([
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ]);

        $this->actingAs($user)
            ->getJson(route('shopper.orders.fulfillment.print-label', $order))
            ->assertForbidden();
    }

    public function test_archive_action_catches_cancel_failure_and_keeps_order_unarchived(): void
    {
        $admin = $this->admin();
        $method = PaymentMethod::factory()->create([
            'title' => 'Transfer Manual',
            'slug' => 'manual-transfer-archive',
            'driver' => 'manual',
            'is_enabled' => true,
        ]);
        $order = Order::factory()->create([
            'currency_code' => 'IDR',
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'payment_method_id' => $method->id,
        ]);

        Event::listen(OrderCancelled::class, static function (): void {
            throw new RuntimeException('Simulated archive cancel failure');
        });

        Livewire::actingAs($admin)
            ->test(OrderDetail::class, ['order' => $order])
            ->callAction('archive')
            ->assertNotified('Gagal membatalkan pesanan.');

        $this->assertNotSame(OrderStatus::Archived, $order->refresh()->status);
    }

    public function test_mark_complete_visibility_excludes_cancelled_shipments_and_blocks_all_cancelled(): void
    {
        $this->requireModules('Komerce');

        config()->set('komerce.shipping_delivery_api_key', 'test-delivery-key');
        config()->set('komerce.rajaongkir.delivery_base_url', 'https://delivery.example.invalid');
        $this->registerKomerceAddon();
        $admin = $this->admin();

        $order = $this->orderWithShipment([
            'driver' => 'komerce',
            'status' => NormalizeShipmentStatus::DELIVERED,
            'awb' => 'JNE-DELIVERED-1',
            'tracking_number' => 'JNE-DELIVERED-1',
        ], [
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
        ]);

        $inv2 = Inventory::factory()->create([
            'name' => 'Gudang Batal',
            'shipping_origins' => ['komerce' => '17249'],
        ]);
        OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $inv2->id,
            'driver' => 'komerce',
            'carrier_code' => 'jne',
            'service_code' => 'REG',
            'cost' => 12000,
            'currency_code' => 'IDR',
            'status' => NormalizeShipmentStatus::CANCELLED,
        ]);

        Livewire::actingAs($admin)
            ->test(OrderDetail::class, ['order' => $order])
            ->assertActionVisible('markComplete')
            ->callAction('markComplete')
            ->assertNotified('Pesanan diselesaikan setelah kurir menandai terkirim.');

        $this->assertSame(OrderStatus::Completed, $order->refresh()->status);

        $orderAllCancelled = $this->orderWithShipment([
            'driver' => 'komerce',
            'status' => NormalizeShipmentStatus::CANCELLED,
        ], [
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
        ]);

        Livewire::actingAs($admin)
            ->test(OrderDetail::class, ['order' => $orderAllCancelled])
            ->assertActionHidden('markComplete');
    }

    public function test_order_allocation_override_finance_ops_and_payment_transactions_components_work(): void
    {
        $admin = $this->admin();
        $invA = Inventory::factory()->create(['name' => 'Gudang Alpha', 'is_default' => true]);
        $invB = Inventory::factory()->create(['name' => 'Gudang Beta', 'is_default' => false]);
        $product = Product::factory()->standard()->create(['name' => 'Produk QA Panel', 'sku' => 'QA-PNL-1']);
        $product->mutateStock($invA->id, 10);
        $product->mutateStock($invB->id, 10);

        $order = Order::factory()->create([
            'currency_code' => 'IDR',
            'price_amount' => 100_000,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_type' => $product->getMorphClass(),
            'product_id' => $product->id,
            'name' => $product->name,
            'quantity' => 2,
            'unit_price_amount' => 50_000,
        ]);
        $shipmentA = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $invA->id,
            'status' => 'pending',
            'cost' => 10_000,
        ]);
        $lineA = OrderShipmentLine::query()->create([
            'order_shipment_id' => $shipmentA->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'qty' => 1,
        ]);
        $shipmentB = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $invB->id,
            'status' => 'pending',
            'cost' => 10_000,
        ]);
        $lineB = OrderShipmentLine::query()->create([
            'order_shipment_id' => $shipmentB->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'qty' => 1,
        ]);

        // OrderAllocationOverride: switching shipment_line_id syncs from_inventory_id; empty qty fails validation cleanly.
        Livewire::actingAs($admin)
            ->test(OrderAllocationOverride::class, ['order' => $order])
            ->assertOk()
            ->assertSet('shipment_line_id', $lineA->id)
            ->assertSet('from_inventory_id', $invA->id)
            ->set('shipment_line_id', $lineB->id)
            ->assertSet('from_inventory_id', $invB->id)
            ->set('qty', '')
            ->call('applyOverride')
            ->assertHasErrors(['qty' => 'required']);

        // OrderFinanceOpsPanel: refundForm renders & records a partial refund cleanly.
        Livewire::actingAs($admin)
            ->test(OrderFinanceOpsPanel::class, ['order' => $order])
            ->assertOk()
            ->assertSee('Nominal Refund')
            ->set('refundAmount', 40_000)
            ->set('refundMethod', 'manual_bank_transfer')
            ->set('refundReference', 'TRF-QA-01')
            ->set('refundReason', 'Pengembalian sebagian sesuai permintaan')
            ->call('recordRefund')
            ->assertHasNoErrors()
            ->assertSet('refundAmount', 60_000);

        // OrderPaymentTransactions: Filament table renders rows and empty state cleanly.
        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'driver' => 'komerce',
            'type' => 'capture',
            'status' => 'success',
            'amount' => 100_000,
            'currency_code' => 'IDR',
            'reference' => 'KPAY-TBL-01',
            'notes' => 'Lunas VA BCA',
        ]);

        Livewire::actingAs($admin)
            ->test(OrderPaymentTransactions::class, ['order' => $order])
            ->assertOk()
            ->assertSee('TRF-QA-01')
            ->assertSee('KPAY-TBL-01')
            ->assertSee('2 catatan')
            ->call('refreshOrder')
            ->assertOk();
    }

    public function test_order_summary_shows_gross_subtotal_coupon_code_and_refreshes_on_order_updated(): void
    {
        $admin = $this->admin();
        $product = Product::factory()->standard()->create(['name' => 'Kabel Spiral', 'sku' => 'KBL-01']);

        $discount = Discount::query()->create([
            'code' => 'OCEAN10',
            'type' => DiscountType::Percentage,
            'value' => 10,
            'apply_to' => DiscountApplyTo::Order,
            'min_required' => DiscountRequirement::None,
            'eligibility' => DiscountEligibility::Everyone,
            'is_active' => true,
            'start_at' => now()->subDay(),
        ]);

        $order = Order::factory()->create([
            'currency_code' => 'IDR',
            'price_amount' => 171_200,
            'tax_amount' => 15_876,
            'discount_id' => $discount->id,
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_type' => $product->getMorphClass(),
            'product_id' => $product->id,
            'name' => $product->name,
            'quantity' => 2,
            'unit_price_amount' => 89_000,
            'discount_amount' => 17_800,
            'unit_cost_amount' => 57_900,
        ]);
        OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => Inventory::factory()->create()->id,
            'status' => 'pending',
            'cost' => 11_000,
        ]);

        // Subtotal must be gross (2 x 89.000 = 178.000), NOT post-discount 160.200,
        // so 178.000 - 17.800 (OCEAN10) + 11.000 = 171.200 reconciles visually.
        $summary = Livewire::actingAs($admin)
            ->test(OrderSummary::class, ['order' => $order])
            ->assertOk()
            ->assertSee('178.000')
            ->assertSee('OCEAN10')
            ->assertSee('17.800')
            ->assertSee('11.000')
            ->assertSee('171.200')
            ->assertSee('2 item');

        // Updating payment_status + invoice and dispatching order.updated must refresh OrderSummary & OrderDetail reactively.
        $order->forceFill([
            'payment_status' => PaymentStatus::Paid,
            'invoice_number' => 'INV-QA-REACT-01',
        ])->save();

        $summary->dispatch('order.updated')
            ->assertSee('INV-QA-REACT-01');

        Livewire::actingAs($admin)
            ->test(OrderDetail::class, ['order' => $order->fresh()])
            ->dispatch('order.updated')
            ->assertOk();
    }

    public function test_simulate_generate_awb_blocks_unpaid_non_cod_orders_and_allows_cod_orders(): void
    {
        $this->requireModules('Komerce');

        config()->set('komerce.shipping_delivery_api_key', 'test-delivery-key');
        config()->set('komerce.rajaongkir.delivery_base_url', 'https://delivery.example.invalid');
        $this->registerKomerceAddon();
        $admin = $this->admin();

        $unpaidVaOrder = $this->orderWithShipment(['driver' => 'komerce'], [
            'payment_status' => PaymentStatus::Pending,
            'status' => OrderStatus::New,
        ]);
        $unpaidShipment = OrderShipment::query()->where('order_id', $unpaidVaOrder->id)->firstOrFail();

        Livewire::actingAs($admin)
            ->test(KomerceOrderShipping::class, ['order' => $unpaidVaOrder])
            ->assertDontSee('Terbitkan Resi Simulasi')
            ->call('simulateGenerateAwb', $unpaidShipment->id)
            ->assertSee('Lunasi pesanan dulu sebelum menerbitkan resi simulasi.');

        $this->assertNull($unpaidShipment->refresh()->awb);

        $codMethod = PaymentMethod::factory()->create([
            'title' => 'COD',
            'slug' => 'cod',
            'driver' => 'manual',
            'is_enabled' => true,
            'metadata' => json_encode(['payment_type' => 'cod']),
        ]);
        $codOrder = $this->orderWithShipment(['driver' => 'komerce'], [
            'payment_method_id' => $codMethod->id,
            'payment_status' => PaymentStatus::Pending,
            'status' => OrderStatus::New,
        ]);
        $codShipment = OrderShipment::query()->where('order_id', $codOrder->id)->firstOrFail();

        Livewire::actingAs($admin)
            ->test(KomerceOrderShipping::class, ['order' => $codOrder])
            ->assertSee('Terbitkan Resi Simulasi')
            ->call('simulateGenerateAwb', $codShipment->id)
            ->assertSee('Nomor resi simulasi berhasil diterbitkan');

        $this->assertNotNull($codShipment->refresh()->awb);
    }

    public function test_order_index_shows_order_grand_total_including_shipping(): void
    {
        $admin = $this->admin();
        $product = Product::factory()->standard()->create(['name' => 'Kabel Index', 'sku' => 'KBL-IDX']);

        $order = Order::factory()->create([
            'currency_code' => 'IDR',
            'price_amount' => 171_200,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_type' => $product->getMorphClass(),
            'product_id' => $product->id,
            'name' => $product->name,
            'quantity' => 2,
            'unit_price_amount' => 89_000,
            'discount_amount' => 17_800,
        ]);

        // OrderIndex must show price_amount (Rp 171.200 including shipping), matching Dashboard & Detail,
        // rather than item-only $order->total() (Rp 160.200).
        Livewire::actingAs($admin)
            ->test(OrderIndex::class)
            ->assertOk()
            ->assertSee('171.200')
            ->assertDontSee('160.200');
    }
}
