<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Actions\Account\SubmitReturnRequest;
use App\Actions\Cpanel\ProcessReturnRequest;
use App\Actions\CreateOrder;
use App\Actions\Orders\CancelOrderWithProviders;
use App\Actions\Orders\RecordOrderRefund;
use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Actions\Shipping\SyncOrderShippingFromShipments;
use App\Actions\Warehouse\OverrideAllocation;
use App\DTO\AllocationPlan;
use App\DTO\ShipmentDraft;
use App\Livewire\Shopper\OrderFinanceOpsPanel;
use App\Livewire\Shopper\OrderSummary;
use App\Livewire\Shopper\Pages\FinanceReports;
use App\Models\AllocationOverrideLog;
use App\Models\OrderShipment;
use App\Models\OrderShipmentLine;
use App\Models\Price;
use App\Models\Product;
use App\Models\User;
use App\Support\ActiveProvider;
use App\Support\FinanceReportService;
use App\Support\OperatorSwitch;
use App\Support\StaffTwoFactor;
use Database\Seeders\GranularPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Laravel\Fortify\Fortify;
use Livewire\Livewire;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\OrderRefundStatus;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Events\Orders\OrderPaid;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderAddress;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\OrderRefund;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\Zone;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class Fase3GovernanceFinanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_granular_sod_permissions_separate_fulfillment_finance_and_refund_authorities(): void
    {
        $this->configureShopperCpanel();
        (new GranularPermissionsSeeder)->run();
        Permission::query()->firstOrCreate(['name' => 'access_dashboard', 'guard_name' => 'web']);
        Permission::query()->firstOrCreate(['name' => 'browse_orders', 'guard_name' => 'web']);
        Permission::query()->firstOrCreate(['name' => 'read_orders', 'guard_name' => 'web']);

        $warehouseStaff = User::factory()->create(['email' => 'wh-sod@example.com']);
        $warehouseStaff->givePermissionTo(['access_dashboard', 'browse_orders', 'read_orders', 'orders.fulfill']);

        $this->assertTrue(Gate::forUser($warehouseStaff)->allows('manage-order-fulfillment'));
        $this->assertTrue(Gate::forUser($warehouseStaff)->denies('orders-mark-paid'));
        $this->assertTrue(Gate::forUser($warehouseStaff)->denies('orders-cancel'));
        $this->assertTrue(Gate::forUser($warehouseStaff)->denies('orders-refund'));
        $this->assertTrue(Gate::forUser($warehouseStaff)->denies('finance-dashboard'));
        $this->assertTrue(Gate::forUser($warehouseStaff)->denies('override-allocation'));

        $order = Order::factory()->create([
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ]);

        Livewire::actingAs($warehouseStaff)
            ->test(OrderFinanceOpsPanel::class, ['order' => $order])
            ->call('recordRefund')
            ->assertForbidden();

        Livewire::actingAs($warehouseStaff)
            ->test(FinanceReports::class)
            ->assertForbidden();

        $financeStaff = User::factory()->create(['email' => 'fin-sod@example.com']);
        $financeStaff->givePermissionTo(['access_dashboard', 'finance.view_dashboard', 'orders.mark_paid']);

        $this->assertTrue(Gate::forUser($financeStaff)->allows('finance-dashboard'));
        $this->assertTrue(Gate::forUser($financeStaff)->allows('orders-mark-paid'));
        $this->assertTrue(Gate::forUser($financeStaff)->denies('manage-order-fulfillment'));
    }

    public function test_staff_2fa_enforcement_and_account_suspension_block_unauthorized_access(): void
    {
        $this->configureShopperCpanel();
        Permission::query()->firstOrCreate(['name' => 'access_dashboard', 'guard_name' => 'web']);
        Permission::query()->firstOrCreate(['name' => 'browse_orders', 'guard_name' => 'web']);

        $staff = User::factory()->create([
            'email' => 'ops-2fa@example.com',
            'store_two_factor_secret' => null,
        ]);
        $staff->givePermissionTo(['access_dashboard', 'browse_orders']);

        config()->set('shopper.auth.require_two_factor', true);

        $this->actingAs($staff)
            ->get(route('shopper.orders.index'))
            ->assertRedirect(route('shopper.profile'));

        $staff->forceFill(['store_two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP')])->save();

        // Holding a second factor is not enough: it must be passed in this session.
        $this->actingAs($staff->fresh())
            ->get(route('shopper.orders.index'))
            ->assertRedirect(route('cpanel.two-factor.show'));

        $this->withSession([StaffTwoFactor::SESSION_KEY => (string) $staff->id])
            ->actingAs($staff->fresh())
            ->get(route('shopper.orders.index'))
            ->assertOk();

        // Suspension blocks cpanel, mobile login API, and web Fortify login.
        $staff->suspend();

        $this->actingAs($staff->fresh())
            ->get(route('shopper.orders.index'))
            ->assertRedirect(route('dashboard'));

        $this->postJson('/api/v1/auth/login', [
            'email' => $staff->email,
            'password' => 'password',
        ])->assertForbidden();

        auth()->logout();
        $this->flushSession();

        $this->post('/login', [
            Fortify::username() => $staff->email,
            'password' => 'password',
        ])->assertSessionHasErrors(Fortify::username());
    }

    public function test_active_provider_db_setting_and_allocation_override_reason_are_honored(): void
    {
        Setting::query()->updateOrCreate(
            ['key' => 'active_payment_provider'],
            ['display_name' => 'Active Payment Provider', 'value' => 'none', 'locked' => true],
        );
        Cache::forget('shopper-setting.active_payment_provider');

        $this->assertSame('manual', ActiveProvider::family(OperatorSwitch::PAYMENT));

        $country = Country::factory()->create(['cca2' => 'ID', 'name' => 'Indonesia']);
        $zone = Zone::factory()->create(['is_enabled' => true]);
        $zone->countries()->attach($country->id);
        $carrier = Carrier::factory()->create(['driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $option = CarrierOption::query()->create([
            'carrier_id' => $carrier->id,
            'zone_id' => $zone->id,
            'name' => 'Reguler',
            'price' => 10000,
            'is_enabled' => true,
        ]);

        $inv1 = Inventory::factory()->create(['is_default' => true, 'name' => 'Gudang A']);
        $inv2 = Inventory::factory()->create(['is_default' => false, 'name' => 'Gudang B']);
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $product->mutateStock($inv1->id, 5);
        $product->mutateStock($inv2->id, 5);

        $order = Order::factory()->create([
            'currency_code' => shopper_currency(),
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'shipping_option_id' => $option->id,
            'zone_id' => $zone->id,
            'metadata' => json_encode(['shipping_address' => ['country_id' => $country->id]], JSON_THROW_ON_ERROR),
        ]);
        $addr = OrderAddress::query()->create([
            'first_name' => 'Andi',
            'last_name' => 'Wijaya',
            'street_address' => 'Jl. Asia Afrika',
            'postal_code' => '40111',
            'city' => 'Bandung',
            'phone' => '08123456789',
            'country_name' => 'Indonesia',
        ]);
        $order->forceFill(['shipping_address_id' => $addr->id])->save();
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_type' => $product->getMorphClass(),
            'product_id' => $product->id,
            'name' => $product->name,
            'sku' => 'OVR-1',
            'quantity' => 2,
            'unit_price_amount' => 50000,
        ]);
        $shipment = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $inv1->id,
            'carrier_code' => 'manual',
            'service_code' => 'REG',
            'cost' => 10000,
            'currency_code' => 'IDR',
            'status' => 'pending',
        ]);
        $line = OrderShipmentLine::query()->create([
            'order_shipment_id' => $shipment->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'qty' => 2,
        ]);

        $actor = User::factory()->create(['email' => 'wh-actor@example.com']);
        resolve(OverrideAllocation::class)->handle(
            order: $order,
            moves: [[
                'shipment_line_id' => $line->id,
                'qty' => 2,
                'from_inventory_id' => $inv1->id,
                'to_inventory_id' => $inv2->id,
            ]],
            actor: $actor,
            reason: 'Dekat alamat tujuan',
        );

        $log = AllocationOverrideLog::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame('Dekat alamat tujuan', $log->payload['reason'] ?? null);

        $debitHistory = InventoryHistory::query()
            ->where('inventory_id', $inv2->id)
            ->where('event', 'allocation_override_debit')
            ->firstOrFail();
        $this->assertSame(-2, (int) $debitHistory->old_quantity);
    }

    public function test_cogs_snapshot_invoice_numbering_pkp_invoice_and_finance_exports(): void
    {
        $this->configureShopperCpanel();
        (new GranularPermissionsSeeder)->run();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);

        $admin = User::factory()->create(['email' => 'cfo@example.com']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        $country = Country::factory()->create(['cca2' => 'ID']);
        $zone = Zone::factory()->create(['is_enabled' => true]);
        $zone->countries()->attach($country->id);

        // A rupiah store (PKP, PPN 11%): checkout sells in IDR only.
        $currency = Currency::query()->firstOrCreate(
            ['code' => 'IDR'],
            [
                'name' => 'Rupiah',
                'symbol' => 'Rp',
                'format' => '1,234.56',
            ],
        );
        Setting::query()->updateOrCreate(['key' => 'default_currency_id'], ['value' => $currency->id]);
        $zone->update(['currency_id' => $currency->id]);
        Cache::flush();

        $inventory = Inventory::factory()->create(['is_default' => true]);
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay(), 'name' => 'Laptop Pro']);
        $product->mutateStock($inventory->id, 10);
        Price::query()->create([
            'priceable_type' => $product->getMorphClass(),
            'priceable_id' => $product->id,
            'amount' => 1110000,
            'cost_amount' => 800000,
            'currency_id' => $currency->id,
        ]);

        $payment = PaymentMethod::factory()->create([
            'title' => 'Manual Transfer',
            'slug' => 'manual',
            'driver' => 'manual',
            'is_enabled' => true,
        ]);
        $zone->paymentMethods()->attach($payment->id);

        Setting::query()->updateOrCreate(['key' => 'is_pkp'], ['display_name' => 'PKP', 'value' => 1, 'locked' => true]);
        Setting::query()->updateOrCreate(['key' => 'company_npwp'], ['display_name' => 'NPWP', 'value' => '01.234.567.8-901.000', 'locked' => true]);
        Setting::query()->updateOrCreate(['key' => 'invoice_prefix'], ['display_name' => 'Prefix', 'value' => 'OMINV', 'locked' => true]);

        $customer = User::factory()->create(['email' => 'b2b-buyer@example.com']);
        $cart = Cart::query()->create(['currency_code' => $currency->code, 'customer_id' => $customer->id]);
        $cart->lines()->create([
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'quantity' => 1,
            'unit_price_amount' => 1110000,
        ]);

        $checkout = [
            'shipping_address' => [
                'first_name' => 'PT Maju',
                'last_name' => 'Jaya',
                'street_address' => 'Jl. Thamrin 10',
                'postal_code' => '10350',
                'city' => 'Jakarta',
                'state' => 'DKI Jakarta',
                'phone_number' => '081200001111',
                'country_id' => $country->id,
            ],
            'shipping_option' => [$this->pickedStoreOption($zone, $country->id, 0)],
            'allocation_plan' => new AllocationPlan([
                new ShipmentDraft($inventory->id, [['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 1]], 1000),
            ]),
            'payment' => [['id' => $payment->id, 'driver' => 'manual', 'title' => 'Manual Transfer']],
        ];

        $this->actingAs($customer);
        $order = resolve(CreateOrder::class)->handle($this->storeCheckout($cart, $checkout), $cart);

        $item = $order->items()->firstOrFail();
        $this->assertSame(800000, (int) $item->unit_cost_amount);
        // The stock rows that reference the order price it once it is cancelled.
        $this->assertSame(-1, (int) InventoryHistory::query()->whereMorphedTo('reference', $order)->where('stockable_id', $product->id)->sum('quantity'));

        $order->forceFill(['payment_status' => PaymentStatus::Paid, 'status' => OrderStatus::Processing])->save();
        event(new OrderPaid($order));

        $order->refresh();
        $this->assertNotNull($order->paid_at);
        $this->assertStringStartsWith('OMINV-'.now()->format('Ym').'-', (string) $order->invoice_number);

        // Printable invoice checks (customer + staff PKP view).
        $this->actingAs($customer)
            ->get(route('account.orders.invoice', $order))
            ->assertOk()
            ->assertSee($order->invoice_number)
            ->assertSee('01.234.567.8-901.000')
            ->assertSee('PPN 11%');

        $margin = resolve(FinanceReportService::class)->profitAndMargin(now()->subDay(), now());
        $this->assertSame(1110000, $margin['summary']['net_revenue']);
        $this->assertSame(800000, $margin['summary']['cogs']);
        $this->assertSame(310000, $margin['summary']['gross_profit']);

        // Reports + OpenSpout XLSX & CSV export checks.
        $this->actingAs($admin)
            ->get(route('shopper.reports.finance'))
            ->assertOk()
            ->assertSee($order->invoice_number);

        $csvResponse = $this->actingAs($admin)
            ->get(route('cpanel.reports.finance.export', ['tab' => 'margin', 'format' => 'csv']));
        $csvResponse->assertOk();
        $this->assertStringContainsString('text/csv', (string) $csvResponse->headers->get('Content-Type'));

        $xlsxResponse = $this->actingAs($admin)
            ->get(route('cpanel.reports.finance.export', ['tab' => 'ppn', 'format' => 'xlsx']));
        $xlsxResponse->assertOk();
        $this->assertStringContainsString('spreadsheetml.sheet', (string) $xlsxResponse->headers->get('Content-Type'));
    }

    public function test_refunded_orders_remain_in_finance_reports_and_do_not_reopen_cod_remittance(): void
    {
        $staff = User::factory()->create();
        $cod = PaymentMethod::factory()->create([
            'slug' => 'cod',
            'driver' => 'manual',
        ]);
        $orders = Order::factory()->count(2)->create([
            'status' => OrderStatus::Completed,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Delivered,
            'payment_method_id' => $cod->id,
            'price_amount' => 111000,
            'paid_at' => now(),
            'created_at' => now(),
            'cod_remitted_at' => now(),
            'net_settlement' => 111000,
        ]);
        $refunds = resolve(RecordOrderRefund::class);
        $refunds->handle($orders[0], 11000, 'Partial refund', $staff);
        $refunds->handle($orders[1], 111000, 'Full refund', $staff);

        $reports = resolve(FinanceReportService::class);
        $from = now()->subDay();
        $to = now();
        $margin = $reports->profitAndMargin($from, $to);
        $this->assertSame(222000, $margin['summary']['gross']);
        $this->assertSame(122000, $margin['summary']['refunds']);
        $this->assertSame(100000, $margin['summary']['net_revenue']);

        $ppn = $reports->ppnReport($from, $to);
        $this->assertSame(90090, $ppn['summary']['dpp']);
        $this->assertSame(9910, $ppn['summary']['ppn']);

        $settlement = $reports->settlementAndCod($from, $to);
        $this->assertSame(222000, $settlement['summary']['net_settlement']);
        $this->assertSame(0, $settlement['summary']['cod_unremitted']);
        $this->assertSame([false, false], array_column($settlement['cod_orders'], 'can_remit'));
    }

    public function test_staff_cancelled_then_refunded_paid_order_stays_in_reports(): void
    {
        $staff = User::factory()->create();
        $manual = PaymentMethod::factory()->create(['slug' => 'bank-transfer', 'driver' => 'manual']);
        $order = Order::factory()->create([
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'payment_method_id' => $manual->id,
            'price_amount' => 111000,
            'paid_at' => now(),
            'currency_code' => 'IDR',
        ]);

        resolve(CancelOrderWithProviders::class)->handle($order, true, 'Stok habis', $staff);
        // The ticket the cpanel cancel dialog opens for a paid order (OrderDetail::cancelOrderAction).
        OrderRefund::query()->create([
            'order_id' => $order->id,
            'status' => OrderRefundStatus::Awaiting,
            'amount' => 111000,
            'currency' => 'IDR',
            'reason' => 'Tiket refund otomatis pembatalan',
        ]);
        resolve(RecordOrderRefund::class)->handle($order->refresh(), 111000, 'Full refund', $staff);

        $order->refresh();
        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertSame(PaymentStatus::Refunded, $order->payment_status);

        $margin = resolve(FinanceReportService::class)->profitAndMargin(now()->subDay(), now());
        $this->assertSame(1, $margin['summary']['orders']);
        $this->assertSame(111000, $margin['summary']['gross'], 'paid sale missing from margin report');
        $this->assertSame(111000, $margin['summary']['refunds']);
        $this->assertSame(0, $margin['summary']['net_revenue']);
    }

    public function test_refund_ticket_awaiting_processing_is_not_counted_as_refunded(): void
    {
        $manual = PaymentMethod::factory()->create(['slug' => 'bank-transfer', 'driver' => 'manual']);
        $order = Order::factory()->create([
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'payment_method_id' => $manual->id,
            'price_amount' => 111000,
            'paid_at' => now(),
            'currency_code' => 'IDR',
        ]);
        foreach ([OrderRefundStatus::Awaiting, OrderRefundStatus::Pending, OrderRefundStatus::Treatment] as $status) {
            OrderRefund::query()->create([
                'order_id' => $order->id,
                'status' => $status,
                'amount' => 50000,
                'currency' => 'IDR',
                'reason' => 'Belum diproses',
            ]);
        }

        $margin = resolve(FinanceReportService::class)->profitAndMargin(now()->subDay(), now());
        $this->assertSame(111000, $margin['summary']['gross']);
        $this->assertSame(0, $margin['summary']['refunds']);
        $this->assertSame(111000, $margin['summary']['net_revenue']);
    }

    public function test_cancelled_order_books_no_cost_of_goods_because_cancelling_restocks(): void
    {
        $staff = User::factory()->create();
        $manual = PaymentMethod::factory()->create(['slug' => 'bank-transfer', 'driver' => 'manual']);
        $promo = Discount::factory()->create(['code' => 'HEMAT10']);
        [$cancelled, $open] = Order::factory()->count(2)->create([
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'payment_method_id' => $manual->id,
            'discount_id' => $promo->id,
            'price_amount' => 111000,
            'paid_at' => now(),
            'currency_code' => 'IDR',
        ])->all();
        foreach ([$cancelled, $open] as $order) {
            OrderItem::query()->create([
                'order_id' => $order->id, 'name' => 'Kabel', 'sku' => 'KBL-'.$order->id, 'quantity' => 1,
                'unit_price_amount' => 100000, 'unit_cost_amount' => 60000,
                'product_type' => 'product', 'product_id' => 1,
            ]);
        }

        resolve(CancelOrderWithProviders::class)->handle($cancelled, true, 'Stok habis', $staff);
        resolve(RecordOrderRefund::class)->handle($cancelled->refresh(), 111000, 'Full refund', $staff);
        $this->assertSame(OrderStatus::Cancelled, $cancelled->refresh()->status);

        $reports = resolve(FinanceReportService::class);
        $margin = $reports->profitAndMargin(now()->subDay(), now());
        $this->assertSame(222000, $margin['summary']['gross']);
        $this->assertSame(111000, $margin['summary']['refunds']);
        $this->assertSame(60000, $margin['summary']['cogs'], 'only the open order sold goods');
        $this->assertSame(40000, $margin['summary']['gross_profit'], 'goods Rp100.000 at HPP Rp60.000; the rest is not profit');
        $rows = collect($margin['rows'])->keyBy('order_id');
        $this->assertSame(0, $rows[$cancelled->id]['cogs']);
        $this->assertSame(0, $rows[$cancelled->id]['gross_profit']);

        $this->assertSame(40000, $reports->promoRoi(now()->subDay(), now())['summary']['net_margin']);

        // The order page's panels ask for read_orders on every render.
        $staff->givePermissionTo(Permission::query()->firstOrCreate(['name' => 'read_orders', 'guard_name' => 'web']));
        Livewire::actingAs($staff)
            ->test(OrderSummary::class, ['order' => $cancelled])
            ->assertViewHas('cogsTotal', 0)
            ->assertViewHas('grossProfit', 0);
    }

    public function test_cancelled_order_books_cost_of_goods_that_shipped_and_were_not_restocked(): void
    {
        $staff = User::factory()->create();
        $manual = PaymentMethod::factory()->create(['slug' => 'bank-transfer', 'driver' => 'manual']);
        $promo = Discount::factory()->create(['code' => 'HEMAT10']);
        $inventory = Inventory::factory()->create(['is_default' => true]);
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $product->mutateStock($inventory->id, 10);
        $order = $this->paidOrderWithDiscount($manual, $promo);
        $this->sellFromWarehouse($order, $product, $inventory, 60000, 'AWB-SHIPPED-1');

        resolve(CancelOrderWithProviders::class)->handle($order, true, 'Pembeli batal saat dikirim', $staff);
        resolve(RecordOrderRefund::class)->handle($order->refresh(), 111000, 'Full refund', $staff);

        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame(9, (int) $product->fresh()->stockInventory($inventory->id), 'the shipped unit is not put back');
        $this->assertCostOfGoodsBooked($order, $staff, 60000);

        // The courier cancels the booked parcel afterwards: the cancel gave no
        // stock back, so the cost stays booked.
        OrderShipment::query()->where('order_id', $order->id)->update(['status' => NormalizeShipmentStatus::CANCELLED]);
        $this->assertCostOfGoodsBooked($order->refresh(), $staff, 60000);
    }

    public function test_cancelled_order_whose_parcel_never_shipped_books_no_cost_of_goods(): void
    {
        $staff = User::factory()->create();
        $manual = PaymentMethod::factory()->create(['slug' => 'bank-transfer', 'driver' => 'manual']);
        $promo = Discount::factory()->create(['code' => 'HEMAT10']);
        $inventory = Inventory::factory()->create(['is_default' => true]);
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $product->mutateStock($inventory->id, 10);
        $order = $this->paidOrderWithDiscount($manual, $promo);
        $this->sellFromWarehouse($order, $product, $inventory, 60000, null);

        resolve(CancelOrderWithProviders::class)->handle($order, true, 'Stok habis', $staff);
        resolve(RecordOrderRefund::class)->handle($order->refresh(), 111000, 'Full refund', $staff);

        $this->assertSame(10, (int) $product->fresh()->stockInventory($inventory->id), 'the unit is put back');
        $this->assertCostOfGoodsBooked($order->refresh(), $staff, 0);
    }

    public function test_cancelled_split_order_books_only_the_parcel_that_shipped(): void
    {
        $staff = User::factory()->create();
        $manual = PaymentMethod::factory()->create(['slug' => 'bank-transfer', 'driver' => 'manual']);
        $promo = Discount::factory()->create(['code' => 'HEMAT10']);
        $gudangA = Inventory::factory()->create(['is_default' => true, 'name' => 'Gudang A']);
        $gudangB = Inventory::factory()->create(['is_default' => false, 'name' => 'Gudang B']);
        $shipped = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $waiting = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $shipped->mutateStock($gudangA->id, 10);
        $waiting->mutateStock($gudangB->id, 10);
        $order = $this->paidOrderWithDiscount($manual, $promo);
        $this->sellFromWarehouse($order, $shipped, $gudangA, 60000, 'AWB-SPLIT-A');
        $this->sellFromWarehouse($order, $waiting, $gudangB, 25000, null);

        resolve(CancelOrderWithProviders::class)->handle($order, true, 'Stok gudang B rusak', $staff);
        resolve(RecordOrderRefund::class)->handle($order->refresh(), 111000, 'Full refund', $staff);

        $this->assertSame(9, (int) $shipped->fresh()->stockInventory($gudangA->id), 'parcel A left the warehouse');
        $this->assertSame(10, (int) $waiting->fresh()->stockInventory($gudangB->id), 'parcel B was put back');
        $this->assertCostOfGoodsBooked($order->refresh(), $staff, 60000);
    }

    public function test_cancelled_order_without_parcel_rows_books_the_stock_its_cancel_kept_out(): void
    {
        $staff = User::factory()->create();
        $manual = PaymentMethod::factory()->create(['slug' => 'bank-transfer', 'driver' => 'manual']);
        $promo = Discount::factory()->create(['code' => 'HEMAT10']);
        $inventory = Inventory::factory()->create(['is_default' => true]);
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $product->mutateStock($inventory->id, 10);
        // Placed without an allocation plan: no parcel rows until fulfilment
        // runs EnsureOrderShipments.
        $order = $this->paidOrderWithDiscount($manual, $promo);
        $this->reserveAtCheckout($order, $product, $inventory, 60000, 1);

        resolve(CancelOrderWithProviders::class)->handle($order, true, 'Stok habis', $staff);
        resolve(RecordOrderRefund::class)->handle($order->refresh(), 111000, 'Full refund', $staff);

        $this->assertSame(9, (int) $product->fresh()->stockInventory($inventory->id), 'D-L2-014: with no parcel row the cancel puts nothing back');
        $this->assertCostOfGoodsBooked($order->refresh(), $staff, 60000);
    }

    public function test_two_lines_of_one_product_share_the_units_still_out(): void
    {
        $staff = User::factory()->create();
        $manual = PaymentMethod::factory()->create(['slug' => 'bank-transfer', 'driver' => 'manual']);
        $promo = Discount::factory()->create(['code' => 'HEMAT10']);
        $inventory = Inventory::factory()->create(['is_default' => true]);
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $product->mutateStock($inventory->id, 10);
        $order = $this->paidOrderWithDiscount($manual, $promo);
        // Two lines of the same product (no unique key prevents it), one unit back in stock.
        $this->reserveAtCheckout($order, $product, $inventory, 60000, 1);
        $this->reserveAtCheckout($order, $product, $inventory, 60000, 1);
        $product->mutateStock($inventory->id, 1, reference: $order);

        resolve(CancelOrderWithProviders::class)->handle($order, true, 'Stok habis', $staff);
        resolve(RecordOrderRefund::class)->handle($order->refresh(), 111000, 'Full refund', $staff);

        $this->assertSame(9, (int) $product->fresh()->stockInventory($inventory->id));
        $this->assertCostOfGoodsBooked($order->refresh(), $staff, 60000);
    }

    public function test_lines_of_one_product_at_different_costs_book_the_same_cost_in_any_read_order(): void
    {
        $staff = User::factory()->create();
        $manual = PaymentMethod::factory()->create(['slug' => 'bank-transfer', 'driver' => 'manual']);
        $promo = Discount::factory()->create(['code' => 'HEMAT10']);
        $inventory = Inventory::factory()->create(['is_default' => true]);
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $product->mutateStock($inventory->id, 10);
        $order = $this->paidOrderWithDiscount($manual, $promo);
        $this->reserveAtCheckout($order, $product, $inventory, 60000, 1);
        $this->reserveAtCheckout($order, $product, $inventory, 90000, 1);
        $product->mutateStock($inventory->id, 1, reference: $order);

        resolve(CancelOrderWithProviders::class)->handle($order, true, 'Stok habis', $staff);
        resolve(RecordOrderRefund::class)->handle($order->refresh(), 111000, 'Full refund', $staff);

        // The unit still out is booked to the lowest line id, whatever order the database returns.
        $this->assertCostOfGoodsBooked($order->refresh(), $staff, 60000);
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('PRAGMA reverse_unordered_selects = ON');
            try {
                $this->assertCostOfGoodsBooked($order->refresh(), $staff, 60000);
            } finally {
                DB::statement('PRAGMA reverse_unordered_selects = OFF');
            }
        }
    }

    public function test_cancelled_order_books_no_cost_for_a_returned_unit_staff_restocked(): void
    {
        $staff = User::factory()->create();
        $manual = PaymentMethod::factory()->create(['slug' => 'bank-transfer', 'driver' => 'manual']);
        $promo = Discount::factory()->create(['code' => 'HEMAT10']);
        $inventory = Inventory::factory()->create(['is_default' => true]);
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $product->mutateStock($inventory->id, 10);
        $order = $this->paidOrderWithDiscount($manual, $promo);
        $this->sellFromWarehouse($order, $product, $inventory, 60000, 'AWB-RETUR-1', 2);

        // The customer confirmed receipt while the courier still showed the
        // parcel in transit, returned one of the two units, and staff put it back.
        $customer = User::factory()->create();
        $order->forceFill(['status' => OrderStatus::Completed, 'customer_id' => $customer->id])->save();
        $returns = resolve(ProcessReturnRequest::class);
        $rma = resolve(SubmitReturnRequest::class)->handle(
            order: $order->refresh(),
            customer: $customer,
            reason: 'damaged',
            description: 'Satu unit rusak',
            requestedItems: [['order_item_id' => $order->items()->firstOrFail()->id, 'qty' => 1]],
        );
        $returns->approve($rma, $staff);
        $returns->restock($rma, $staff, $inventory->id);
        $this->assertSame(9, (int) $product->fresh()->stockInventory($inventory->id));

        // The next courier update still shows the parcel in transit: the
        // return stands.
        resolve(SyncOrderShippingFromShipments::class)->handle($order->refresh());
        $this->assertSame(ShippingStatus::PartiallyReturned, $order->refresh()->shipping_status);

        resolve(CancelOrderWithProviders::class)->handle($order, true, 'Pembeli batal', $staff);
        resolve(RecordOrderRefund::class)->handle($order->refresh(), 111000, 'Full refund', $staff);

        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame(9, (int) $product->fresh()->stockInventory($inventory->id), 'the unit the customer kept stays out');
        $this->assertCostOfGoodsBooked($order, $staff, 60000);
    }

    public function test_finance_reports_run_the_same_queries_for_more_cancelled_orders(): void
    {
        $staff = User::factory()->create();
        $manual = PaymentMethod::factory()->create(['slug' => 'bank-transfer', 'driver' => 'manual']);
        $promo = Discount::factory()->create(['code' => 'HEMAT10']);
        $inventory = Inventory::factory()->create(['is_default' => true]);
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $product->mutateStock($inventory->id, 100);
        $reports = resolve(FinanceReportService::class);
        $sellAndCancel = function (int $count) use ($manual, $promo, $product, $inventory, $staff): void {
            foreach (range(1, $count) as $n) {
                $order = $this->paidOrderWithDiscount($manual, $promo);
                $this->sellFromWarehouse($order, $product, $inventory, 60000, $n % 2 === 0 ? null : 'AWB-'.$order->id);
                resolve(CancelOrderWithProviders::class)->handle($order, true, 'Batal', $staff);
            }
        };
        $queries = static function (callable $report): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $report();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $sellAndCancel(2);
        $few = [
            $queries(fn () => $reports->profitAndMargin(now()->subDay(), now())),
            $queries(fn () => $reports->promoRoi(now()->subDay(), now())),
        ];
        $sellAndCancel(6);
        $many = [
            $queries(fn () => $reports->profitAndMargin(now()->subDay(), now())),
            $queries(fn () => $reports->promoRoi(now()->subDay(), now())),
        ];

        $this->assertSame($few, $many);
        $this->assertSame(8 * 60000 / 2, $reports->profitAndMargin(now()->subDay(), now())['summary']['cogs'], 'the shipped half stays booked');
    }

    private function paidOrderWithDiscount(PaymentMethod $method, Discount $promo): Order
    {
        return Order::factory()->create([
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'payment_method_id' => $method->id,
            'discount_id' => $promo->id,
            'price_amount' => 111000,
            'paid_at' => now(),
            'currency_code' => 'IDR',
        ]);
    }

    /**
     * Units sold from $inventory as checkout does: the item with its cost
     * snapshot, the stock taken for the order (Shopper's LockingStockReserver),
     * and the parcel that carries them (shipped when it has an AWB).
     */
    private function sellFromWarehouse(Order $order, Product $product, Inventory $inventory, int $unitCost, ?string $awb, int $qty = 1): void
    {
        $this->reserveAtCheckout($order, $product, $inventory, $unitCost, $qty);
        $shipment = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $inventory->id,
            'driver' => 'manual',
            'carrier_code' => 'manual',
            'service_code' => 'Reguler',
            'cost' => 11000,
            'currency_code' => 'IDR',
            'status' => $awb === null ? NormalizeShipmentStatus::PENDING : NormalizeShipmentStatus::IN_TRANSIT,
            'awb' => $awb,
            'tracking_number' => $awb,
        ]);
        $shipment->lines()->create([
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'qty' => $qty,
        ]);
    }

    private function reserveAtCheckout(Order $order, Product $product, Inventory $inventory, int $unitCost, int $qty): void
    {
        OrderItem::query()->create([
            'order_id' => $order->id, 'name' => $product->name, 'sku' => 'SKU-'.$product->id, 'quantity' => $qty,
            'unit_price_amount' => 100000, 'unit_cost_amount' => $unitCost,
            'product_type' => $product->getMorphClass(), 'product_id' => $product->id,
        ]);
        $product->decreaseStock($inventory->id, $qty, reference: $order);
    }

    private function assertCostOfGoodsBooked(Order $order, User $staff, int $cogs): void
    {
        $reports = resolve(FinanceReportService::class);
        $margin = $reports->profitAndMargin(now()->subDay(), now());
        $this->assertSame(111000, $margin['summary']['gross'], 'the cancelled sale stays in the report');
        $this->assertSame(111000, $margin['summary']['refunds'], 'the refund counts once');
        $this->assertSame($cogs, $margin['summary']['cogs']);
        $this->assertSame(-$cogs, $margin['summary']['gross_profit']);

        $this->assertSame(-$cogs, $reports->promoRoi(now()->subDay(), now())['summary']['net_margin']);

        // The order page's panels ask for read_orders on every render.
        $staff->givePermissionTo(Permission::query()->firstOrCreate(['name' => 'read_orders', 'guard_name' => 'web']));
        Livewire::actingAs($staff)
            ->test(OrderSummary::class, ['order' => $order])
            ->assertViewHas('cogsTotal', $cogs)
            ->assertViewHas('grossProfit', -$cogs);
    }
}
