<?php

declare(strict_types=1);

namespace Tests\Feature\Csa;

use App\Integrations\Csa\Csa;
use App\Integrations\Csa\Jobs\SyncOrderToCsaJob;
use App\Integrations\Csa\Livewire\CsaIntegrationPage;
use App\Integrations\Csa\Models\CsaSyncRecord;
use App\Integrations\Csa\Support\CsaSettings;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Shopper\Core\Events\Orders\OrderPaid;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CsaModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        resolve(CsaSettings::class)->flush();
    }

    public function test_keyless_store_keeps_csa_completely_inert(): void
    {
        config()->set('csa.base_url', '');
        config()->set('csa.secret_key', '');
        resolve(CsaSettings::class)->flush();

        $this->assertFalse(Csa::configured());
        $this->assertFalse(Csa::enabled());

        Queue::fake();
        Http::fake();

        $order = Order::factory()->create(['number' => 'ORD-KEYLESS-01']);
        event(new OrderPaid($order));

        Queue::assertNotPushed(SyncOrderToCsaJob::class);
        Http::assertNothingSent();

        $this->artisan('csa:sync-pending')
            ->assertSuccessful();
    }

    public function test_cpanel_csa_configurator_saves_and_resolves_mappings(): void
    {
        $adminRole = Role::query()->firstOrCreate([
            'name' => config('shopper.admin.roles.admin', 'administrator'),
            'guard_name' => 'web',
        ]);
        $admin = User::factory()->create();
        $admin->assignRole($adminRole);

        $bca = PaymentMethod::query()->create([
            'title' => 'BCA Virtual Account',
            'slug' => 'komerce-va-bca',
            'driver' => 'komerce',
            'is_enabled' => true,
        ]);

        $inventory = Inventory::factory()->create([
            'name' => 'OceanMall Cirebon',
            'code' => 'oceanmall-cirebon',
            'is_default' => true,
        ]);

        $this->actingAs($admin);

        Livewire::test(CsaIntegrationPage::class)
            ->set('activeTab', 'config')
            ->fillForm([
                'enabled' => true,
                'api_type' => 'bjual_x',
                'trigger' => 'on_paid',
                'auto_cancel' => true,
                'customer_mode' => 'context',
                'default_bank_code' => 'KTOKO',
                'default_uom' => 'PCS',
                'ppn_percent' => '11',
                'include_shipping' => true,
                'shipping_reason_code' => 'ONGKIR',
                'shipping_description' => 'Ongkos Kirim',
                'other_fee_description' => 'Biaya Lainnya',
                'bank_map' => ['komerce-va-bca' => 'BBCA1'],
                'warehouse_map' => ['oceanmall-cirebon' => 'GDG-CRB'],
            ], 'form')
            ->call('saveSettings')
            ->assertHasNoErrors();

        $settings = resolve(CsaSettings::class);
        $settings->flush();

        $this->assertSame('bjual_x', $settings->apiType());
        $this->assertSame('on_paid', $settings->trigger());
        $this->assertSame(11.0, $settings->ppnPercent());
        $this->assertSame('ONGKIR', $settings->shippingReasonCode());
        $this->assertSame('BBCA1', $settings->resolveBankCode($bca));
        $this->assertSame('GDG-CRB', $settings->resolveWarehouseCode($inventory));
    }

    public function test_non_staff_customer_cannot_access_csa_cpanel_page(): void
    {
        $customer = User::factory()->create();

        $this->actingAs($customer)
            ->get(route('shopper.integrations.csa'))
            ->assertRedirect();

        Livewire::actingAs($customer)
            ->test(CsaIntegrationPage::class)
            ->assertForbidden();
    }

    public function test_browse_orders_staff_cannot_mutate_csa_sync_or_settings_while_fulfillment_staff_can_sync(): void
    {
        $this->configureShopperCpanel();
        config()->set('csa.base_url', 'https://csa.example.invalid');
        config()->set('csa.secret_key', 'secret-token');
        resolve(CsaSettings::class)->flush();

        Permission::query()->firstOrCreate(['name' => 'access_dashboard', 'guard_name' => 'web']);
        Permission::query()->firstOrCreate(['name' => 'browse_orders', 'guard_name' => 'web']);
        Permission::query()->firstOrCreate(['name' => 'orders.fulfill', 'guard_name' => 'web']);

        $order = Order::factory()->create(['number' => 'ORD-CSA-SOD-1']);
        $failedRecord = CsaSyncRecord::query()->create([
            'order_id' => $order->id,
            'document_kind' => CsaSyncRecord::KIND_SALE,
            'api_type' => CsaSyncRecord::API_BJUAL,
            'pos_reference' => $order->number,
            'status' => CsaSyncRecord::STATUS_FAILED,
        ]);

        $syncedOrder = Order::factory()->create(['number' => 'ORD-CSA-SOD-2']);
        $syncedRecord = CsaSyncRecord::query()->create([
            'order_id' => $syncedOrder->id,
            'document_kind' => CsaSyncRecord::KIND_SALE,
            'api_type' => CsaSyncRecord::API_BJUAL,
            'pos_reference' => $syncedOrder->number,
            'csa_customer_id' => 'CUST-CSA-1',
            'csa_document_number' => 'DOC-CSA-1',
            'status' => CsaSyncRecord::STATUS_SYNCED,
        ]);

        // Read-only browse_orders staff can view queue, but cannot sync, cancel, or change settings.
        $readOnlyStaff = User::factory()->create(['email' => 'csa-readonly@example.com']);
        $readOnlyStaff->givePermissionTo(['access_dashboard', 'browse_orders']);

        Livewire::actingAs($readOnlyStaff)
            ->test(CsaIntegrationPage::class)
            ->assertOk()
            ->assertDontSee('Sinkronkan Tertunda')
            ->assertTableActionHidden('retry', $failedRecord)
            ->assertTableActionHidden('cancelCsa', $syncedRecord)
            ->call('syncPendingNow')
            ->assertForbidden();

        Livewire::actingAs($readOnlyStaff)
            ->test(CsaIntegrationPage::class)
            ->call('saveSettings')
            ->assertForbidden();

        // Fulfillment staff (orders.fulfill) can view & trigger sync/cancel, but still cannot change settings.
        $fulfillmentStaff = User::factory()->create(['email' => 'csa-fulfill@example.com']);
        $fulfillmentStaff->givePermissionTo(['access_dashboard', 'browse_orders', 'orders.fulfill']);

        Http::fake();

        Livewire::actingAs($fulfillmentStaff)
            ->test(CsaIntegrationPage::class)
            ->assertOk()
            ->assertSee('Sinkronkan Tertunda')
            ->assertTableActionVisible('retry', $failedRecord)
            ->assertTableActionVisible('cancelCsa', $syncedRecord)
            ->call('syncPendingNow')
            ->assertOk();

        Livewire::actingAs($fulfillmentStaff)
            ->test(CsaIntegrationPage::class)
            ->call('saveSettings')
            ->assertForbidden();
    }

    public function test_csa_status_command_runs_cleanly(): void
    {
        $this->artisan('csa:status')->assertSuccessful();
    }
}
