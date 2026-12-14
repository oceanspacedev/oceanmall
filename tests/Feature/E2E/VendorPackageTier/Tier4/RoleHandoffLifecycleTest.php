<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier4;

use App\Livewire\Shopper\OrderNotes;
use App\Models\OrderNote;
use App\Models\OrderShipment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Spatie\Permission\Models\Role;
use Tests\Feature\E2E\VendorPackageTier\Support\KomerceHttpFakeBuilder;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;

/**
 * One persistent order, separate synthetic actors, real application
 * HTTP/Livewire entry points and database state; provider I/O is mocked.
 * Inherits the fixture setup and stray-HTTP prohibition from the tier suite.
 */
final class RoleHandoffLifecycleTest extends VendorPackageTierTestCase
{
    public function test_one_order_handoffs_from_customer_to_admin_finance_warehouse_cs_and_customer(): void
    {
        if (getenv('OCEANMALL_QA_HANDOFF') !== '1') {
            $this->markTestSkipped('Dedicated transaction QA workflow only.');
        }
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertSame('oceanmall_transaction_test', DB::connection()->getDatabaseName());

        $this->applyTier('komship')
            ->withPaymentStatus('KOMPAY-VA-1', 'PENDING', 112000)
            ->apply();

        $admin = $this->fixtures->createAdmin();
        $customer = $this->fixtures->createVerifiedCustomer();
        $finance = $this->staff('finance', ['access_dashboard', 'browse_orders', 'read_orders', 'orders.mark_paid', 'finance.view_dashboard']);
        $warehouse = $this->staff('warehouse', ['access_dashboard', 'browse_orders', 'read_orders', 'orders.fulfill']);
        $cs = $this->staff('customer-service', ['access_dashboard', 'browse_orders', 'read_orders', 'edit_orders', 'orders.cancel']);
        $manager = $this->staff('manager', ['access_dashboard', 'browse_orders', 'read_orders', 'finance.view_dashboard']);
        $this->assertCount(6, array_unique([$admin->id, $customer->id, $finance->id, $warehouse->id, $cs->id, $manager->id]));

        // Fixture: a sellable product in Gudang Cirebon; no production data.
        $product = $this->fixtures->createStockedProduct(100000, 10, 500);
        $inventoryId = $this->fixtures->inventory->id;
        $this->assertSame(10, $product->stockInventory($inventoryId));

        // Customer uses the actual storefront cart and checkout entry points.
        $this->actingAs($customer)->withSession(['zone_country_code' => 'ID']);
        $this->get(route('shop.product', $product))->assertOk();
        $this->webAddToCart($product, 1, $customer)->assertRedirect()->assertSessionDoesntHaveErrors();
        $this->webLoadCheckout($customer, 1)->assertOk();
        $this->webSearchDestinations($customer, 'Gambir')->assertOk()->assertJsonPath('data.0.id', '17601');
        $this->webSaveShippingAddress($customer)->assertRedirect(route('shop.checkout.index'));
        $this->webLoadCheckout($customer, 2)->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('deliveryOptions.0.driver', 'komerce')
                ->where('deliveryOptions.0.service_code', 'jne:JNEFlat'));
        $this->webPickShippingOption($customer, 'jne:JNEFlat')->assertRedirect(route('shop.checkout.index'));
        $this->webPlaceOrder($customer, $this->fixtures->paymentMethods['bca']->id)->assertRedirect();

        $order = Order::query()->where('customer_id', $customer->id)->latest('id')->firstOrFail();
        $shipment = OrderShipment::query()->where('order_id', $order->id)->firstOrFail();
        $number = $order->number;
        $this->assertSame(112000, (int) $order->price_amount);
        $this->assertSame(PaymentStatus::Pending, $order->payment_status);
        $this->assertSame(9, $product->fresh()->stockInventory($inventoryId));
        $this->assertSame((int) $inventoryId, (int) $shipment->inventory_id);
        $this->assertSame(1, (int) $order->items()->sum('quantity'));
        $this->webCheckoutSuccess($customer, $order)->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.number', $number)
                ->where('paymentAction.kind', 'instructions')
                ->where('paymentAction.data.payment_id', 'KOMPAY-VA-1'));
        $this->stage('customer', 'checkout and VA instruction', $order);

        // Admin opens the placed order in the staff panel (still unpaid).
        $this->actingAs($admin)->get(route('shopper.orders.detail', $order))->assertOk()->assertSee($number);
        $this->stage('admin', 'inspect order and warehouse allocation', $order);

        // A real warehouse label must not exist for an unpaid, AWB-less order.
        $this->actingAs($warehouse)
            ->get(route('shopper.orders.warehouse.bulk-labels', ['orders' => (string) $order->id]))
            ->assertStatus(422)->assertViewIs('shopper.shipping.label-error');

        // Simulated payment provider verifies/settles the exact order, not a DB edit.
        KomerceHttpFakeBuilder::forTier('komship')->withPaymentStatus('KOMPAY-VA-1', 'PAID', 112000)->apply();
        $this->postSignedKomercePaymentWebhook([
            'payment_id' => 'KOMPAY-VA-1',
            'order_id' => $number,
            'status' => 'PAID',
            'amount' => 112000,
        ])->assertOk();
        $order->refresh();
        $shipment->refresh();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame(OrderStatus::Processing, $order->status);
        $this->assertSame('RO-E2E-1', $shipment->external_reference);
        $this->assertSame('JNE-E2E-1', $shipment->awb);
        $this->assertSame('labeled', $shipment->status);
        $this->stage('payment-provider (mock)', 'verified payment and automated AWB', $order);

        // Finance has its own permissions and opens the real invoice and margin export.
        $invoice = $this->actingAs($finance)
            ->get(route('cpanel.orders.invoice', $order))->assertOk()->assertSee($number);
        $this->evidence('finance-invoice.html', $invoice->getContent());
        $report = $this->actingAs($finance)->get(route('cpanel.reports.finance.export', [
            'tab' => 'margin', 'format' => 'csv',
            'from' => now()->subDay()->toDateString(), 'to' => now()->addDay()->toDateString(),
        ]))->assertOk();
        $csv = $report->streamedContent();
        $this->assertStringContainsString($number, $csv);
        $this->evidence('finance-margin.csv', $csv);
        $this->stage('finance', 'invoice and margin report reference same paid order', $order);

        // Warehouse uses its own account: printable pick list, packing slip,
        // thermal label view and provider PDF link on this very shipment.
        $pick = $this->actingAs($warehouse)
            ->get(route('shopper.orders.warehouse.pick-list', ['orders' => (string) $order->id]))
            ->assertOk()->assertSee($product->name);
        $this->evidence('warehouse-pick-list.html', $pick->getContent());
        $packing = $this->actingAs($warehouse)
            ->get(route('shopper.orders.warehouse.packing-slip', $order))
            ->assertOk()->assertSee($number)->assertSee($product->name);
        $this->evidence('warehouse-packing-slip.html', $packing->getContent());
        $bulk = $this->actingAs($warehouse)
            ->get(route('shopper.orders.warehouse.bulk-labels', ['orders' => (string) $order->id]))
            ->assertOk()->assertViewIs('shopper.shipping.bulk-labels')->assertSee($shipment->awb);
        $labels = $bulk->viewData('labels');
        $this->assertCount(1, $labels, 'Exactly one label must match this one shipment.');
        $entry = $labels[0];
        $label = $entry['shipment'];
        $address = $order->shippingAddress;
        $this->assertSame((int) $order->id, (int) $entry['order']->id);
        $this->assertSame($number, $entry['order']->number);
        $this->assertSame((int) $shipment->id, (int) $label['id']);
        $this->assertSame((int) $inventoryId, (int) $label['inventory_id']);
        $this->assertSame($shipment->awb, $label['awb']);
        $this->assertSame('jne', $label['carrier_code']);
        $expectedService = strtoupper((string) ($shipment->service_name ?: $shipment->service_code));
        if (str_contains($expectedService, ':')) {
            $expectedService = substr($expectedService, strrpos($expectedService, ':') + 1);
        }
        $this->assertSame(trim($expectedService), $label['service']);
        $this->assertSame($this->fixtures->inventory->name, $label['shipper_name']);
        $this->assertStringContainsString($this->fixtures->inventory->street_address, $label['shipper_address']);
        $this->assertSame(trim($address->first_name.' '.$address->last_name), $label['receiver_name']);
        $this->assertStringContainsString($address->street_address, $label['receiver_address']);
        $this->assertStringContainsString($address->city, $label['receiver_address']);
        $this->assertStringContainsString((string) $address->postal_code, $label['receiver_address']);
        $this->assertSame((string) ($address->phone_number ?? $address->phone ?? '-'), $label['receiver_phone']);
        $this->assertSame(0, (int) $label['cod_amount'], 'A prepaid VA package must not demand cash.');
        $this->assertCount(1, $label['lines']);
        $this->assertSame((int) $product->id, (int) $label['lines'][0]['purchasable_id']);
        $this->assertSame($product->name, $label['lines'][0]['name']);
        $this->assertSame(1, (int) $label['lines'][0]['qty']);
        $bulk->assertSee($label['receiver_name'])->assertSee($label['receiver_address'])
            ->assertSee($label['receiver_phone'])->assertSee($label['shipper_name'])
            ->assertSee($label['carrier'])->assertSee($label['service'])
            ->assertSee($product->name)->assertSee('aria-label="'.$shipment->awb.'"', false);
        $this->evidence('warehouse-thermal-label.html', $bulk->getContent());
        $this->evidence('warehouse-label-match.json', json_encode([
            'order_number' => $number, 'order_id' => $order->id, 'shipment_id' => $shipment->id,
            'awb' => $label['awb'], 'carrier' => $label['carrier_code'], 'service' => $label['service'],
            'warehouse' => $label['shipper_name'], 'recipient' => $label['receiver_name'],
            'address' => $label['receiver_address'], 'phone' => $label['receiver_phone'],
            'cod_amount' => $label['cod_amount'], 'lines' => $label['lines'],
            'barcode_rendered' => true,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $this->cpanelPrintLabel($warehouse, $order, $shipment->id)
            ->assertRedirect('https://delivery.example.invalid/order/storage/label/RO-E2E-1.pdf');
        $this->stage('warehouse', 'pick list, packing slip, thermal label and provider PDF link', $order);

        // CS records an internal note with authenticated author; no hand-edited DB state.
        $note = 'QA: Gudang selesai packing; resi sudah terbit.';
        Livewire::actingAs($cs)->test(OrderNotes::class, ['order' => $order->fresh()])
            ->set('body', $note)->call('addNote')->assertHasNoErrors();
        $this->assertTrue(OrderNote::query()->where('order_id', $order->id)
            ->where('user_id', $cs->id)->where('body', $note)->exists());
        $this->stage('customer-service', 'recorded internal logistics update', $order);

        // Mock courier changes tracking via the application's provider boundary.
        $this->postDeliveryWebhook([
            'order_no' => 'RO-E2E-1',
            'cnote' => 'JNE-E2E-1',
            'status' => 'ON_PROCESS',
        ], 'PUT')->assertOk()->assertJson(['status' => 'handled']);
        $shipment->refresh();
        $this->assertSame('in_transit', $shipment->status);
        $this->assertSame('Manifested at Cirebon Hub', data_get($shipment->metadata, 'komerce.tracking_history.0.description'));
        $this->stage('courier (mock)', 'in transit with tracking history', $order);

        // Customer follows the same order and confirms physical receipt.
        $this->apiShowOrder($customer, $number)->assertOk()->assertJsonPath('data.payment_status', PaymentStatus::Paid->value);
        $this->apiConfirmReceived($customer, $number)->assertOk()
            ->assertJsonPath('data.status', OrderStatus::Completed->value)
            ->assertJsonPath('data.shipping_status', ShippingStatus::Delivered->value);
        $order->refresh();
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame(ShippingStatus::Delivered, $order->shipping_status);
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame(9, $product->fresh()->stockInventory($inventoryId));
        $this->assertSame($number, $order->number);
        $this->stage('customer', 'confirmed receipt; paid, completed, delivered; stock 9', $order);

        // Manager independently reviews the completed order.
        $this->actingAs($manager)->get(route('cpanel.orders.invoice', $order))->assertOk()->assertSee($number);
        $this->stage('manager', 'reviewed final invoice for the completed order', $order);

        Http::assertSent(fn ($req): bool => str_contains($req->url(), '/order/api/v1/orders/store'));
        Http::assertSent(fn ($req): bool => str_contains($req->url(), '/order/api/v1/pickup/request'));
        Http::assertSent(fn ($req): bool => str_contains($req->url(), '/order/api/v1/orders/print-label'));
        $this->evidence('handoff.json', json_encode([
            'mode' => 'synthetic providers; actual application HTTP/Livewire and MySQL',
            'order' => $number, 'stock_before' => 10, 'stock_after' => 9,
            'amount_idr' => 112000, 'awb' => $shipment->awb, 'steps' => $this->steps,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    private array $steps = [];

    private function staff(string $name, array $permissions): User
    {
        $role = Role::query()->firstOrCreate(['name' => 'qa-'.$name, 'guard_name' => 'web']);
        $role->syncPermissions($permissions);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function stage(string $role, string $operation, Order $order): void
    {
        $order->refresh();
        $this->steps[] = [
            'role' => $role, 'operation' => $operation, 'order' => $order->number,
            'payment_status' => $order->payment_status->value,
            'order_status' => $order->status->value,
            'shipping_status' => $order->shipping_status->value,
        ];
        $this->evidence('handoff-progress.json', json_encode($this->steps, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    private function evidence(string $filename, string $content): void
    {
        $dir = getenv('OCEANMALL_QA_EVIDENCE_DIR');
        if (is_string($dir) && $dir !== '' && is_dir($dir)) {
            file_put_contents($dir.DIRECTORY_SEPARATOR.$filename, $content, LOCK_EX);
        }
    }
}
