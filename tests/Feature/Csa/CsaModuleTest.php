<?php

declare(strict_types=1);

namespace Tests\Feature\Csa;

use App\Integrations\Csa\Csa;
use App\Integrations\Csa\Jobs\SyncOrderToCsaJob;
use App\Integrations\Csa\Livewire\CsaIntegrationPage;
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

    public function test_csa_status_command_runs_cleanly(): void
    {
        $this->artisan('csa:status')->assertSuccessful();
    }
}
