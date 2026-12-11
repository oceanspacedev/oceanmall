<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Models\User;
use App\Support\StaffTwoFactor;
use Database\Seeders\GranularPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class StaffTwoFactorEnforcementTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_without_2fa_cannot_bypass_via_x_livewire_header_or_custom_cpanel_routes(): void
    {
        $this->configureShopperCpanel();
        (new GranularPermissionsSeeder)->run();

        $adminRole = Role::query()->firstOrCreate(['name' => 'administrator', 'guard_name' => 'web']);
        $admin = User::factory()->create([
            'email' => 'strict-2fa-admin@example.com',
            'store_two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
        ]);
        $admin->assignRole($adminRole);

        $order = Order::factory()->create([
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ]);

        // What config/shopper/auth.php yields when 2FA is required: the setup
        // panel (2fa_enabled) is always on with it.
        config()->set('shopper.auth.require_two_factor', true);
        config()->set('shopper.auth.2fa_enabled', true);

        // 1) Normal cpanel page redirects to profile.
        $this->actingAs($admin)
            ->get(route('shopper.dashboard'))
            ->assertRedirect(route('shopper.profile'));

        // 2) Forged X-Livewire header on a cpanel route must NOT bypass 2FA.
        $this->actingAs($admin)
            ->withHeader('X-Livewire', 'true')
            ->get(route('shopper.products.index'))
            ->assertRedirect(route('shopper.profile'));
        $this->flushHeaders();

        // 3) Custom web-group /cpanel/* routes must ALSO enforce 2FA.
        $this->actingAs($admin)
            ->get(route('cpanel.reports.finance.export', ['tab' => 'margin', 'format' => 'csv']))
            ->assertRedirect(route('shopper.profile'));

        $this->actingAs($admin)
            ->get(route('cpanel.orders.invoice', $order))
            ->assertRedirect(route('shopper.profile'));

        $this->actingAs($admin)
            ->get(route('shopper.orders.warehouse.pick-list'))
            ->assertRedirect(route('shopper.profile'));

        $this->actingAs($admin)
            ->postJson(route('shopper.orders.fulfillment.override-allocation', $order), [
                'moves' => [['qty' => 1, 'from_inventory_id' => 1, 'to_inventory_id' => 2]],
            ])
            ->assertForbidden();

        // 4) /cpanel/profile stays reachable AND renders the 2FA setup component so staff is never locked out.
        $this->actingAs($admin)
            ->get(route('shopper.profile'))
            ->assertOk()
            ->assertSee('shopper-account.two-factor');

        // 5) Once 2FA is enabled and its code passed in this session (D-L5-1),
        //    custom and standard cpanel routes work normally.
        $admin->forceFill(['store_two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP')])->save();

        $this->actingAs($admin->fresh())
            ->get(route('cpanel.orders.invoice', $order))
            ->assertRedirect(route('cpanel.two-factor.show'));

        $this->withSession([StaffTwoFactor::SESSION_KEY => (string) $admin->id, 'shopper.auth.user' => $admin->id])
            ->actingAs($admin->fresh())
            ->get(route('cpanel.orders.invoice', $order))
            ->assertOk();

        $this->actingAs($admin->fresh())
            ->get(route('cpanel.reports.finance.export', ['tab' => 'margin', 'format' => 'csv']))
            ->assertOk();
    }
}
