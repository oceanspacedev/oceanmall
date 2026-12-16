<?php

declare(strict_types=1);

namespace Tests\Feature\Csa;

use App\Integrations\Csa\Livewire\CsaIntegrationPage;
use App\Integrations\Csa\Support\CsaSettings;
use App\Models\User;
use Database\Seeders\GranularPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * A-CP-09: "Lihat Metrik Keuangan & Laporan" (finance.view_dashboard) is a
 * read-only permission, yet it rewrote the CSA posting settings (PPN, default
 * customer, auto cancel). Changing them needs the store settings permission.
 */
final class CsaSettingsPermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        (new GranularPermissionsSeeder)->run();
        foreach (['access_dashboard', 'browse_orders', 'access_setting'] as $name) {
            Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
    }

    public function test_a_finance_viewer_cannot_change_posting_settings(): void
    {
        $viewer = User::factory()->create();
        $viewer->givePermissionTo(['access_dashboard', 'finance.view_dashboard']);

        Livewire::actingAs($viewer)->test(CsaIntegrationPage::class)
            ->assertOk()
            ->assertViewHas('canManageSettings', false)
            ->set('data.ppn_percent', '0')
            ->set('data.default_customer_id', 'CUST-BY-VIEWER')
            ->call('saveSettings')
            ->assertForbidden();

        $this->assertNotSame('CUST-BY-VIEWER', resolve(CsaSettings::class)->all()['default_customer_id'] ?? null);
    }

    public function test_a_settings_manager_changes_posting_settings(): void
    {
        $manager = User::factory()->create();
        $manager->givePermissionTo(['access_dashboard', 'browse_orders', 'access_setting']);

        Livewire::actingAs($manager)->test(CsaIntegrationPage::class)
            ->assertViewHas('canManageSettings', true)
            ->set('data.default_customer_id', 'CUST-BY-MANAGER')
            ->call('saveSettings')
            ->assertHasNoErrors();

        $settings = resolve(CsaSettings::class);
        $settings->flush();
        $this->assertSame('CUST-BY-MANAGER', $settings->all()['default_customer_id']);
    }
}
