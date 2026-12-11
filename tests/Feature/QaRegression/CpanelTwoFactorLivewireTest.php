<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Livewire\Shopper\Account\TwoFactor;
use App\Livewire\Shopper\OrderFulfillment;
use App\Livewire\Shopper\OrderSummary;
use App\Models\User;
use App\Support\StaffTwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Attributes\On;
use Livewire\Livewire;
use ReflectionMethod;
use Shopper\Events\TwoFactor\TwoFactorAuthenticationEnabled;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CpanelTwoFactorLivewireTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_two_factor_component_handles_dispatched_confirm_password_events(): void
    {
        $this->configureShopperCpanel();
        config()->set('shopper.auth.2fa_enabled', true);

        $role = Role::query()->firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $staff = User::factory()->create(['email' => '2fa-ui@example.com']);
        $staff->assignRole($role);

        // Confirm password in session (simulating Shopper ConfirmsPasswords modal completion)
        session(['auth.password_confirmed_at' => time()]);

        Livewire::actingAs($staff)
            ->test(TwoFactor::class)
            ->dispatch('enableTwoFactorAuthentication')
            ->assertSee('Menunggu verifikasi')
            ->assertSee('Konfirmasi kode')
            ->assertSee(__('shopper::pages/auth.account.two_factor_disabled'))
            ->assertDontSee(__('shopper::pages/auth.account.two_factor_enabled'));

        $staff->refresh();
        $this->assertNull($staff->store_two_factor_secret);
        $this->assertNotNull($staff->store_two_factor_pending_secret);
        $this->assertNotNull($staff->store_two_factor_pending_recovery_codes);
        $originalCodes = $staff->store_two_factor_pending_recovery_codes;

        Livewire::actingAs($staff)
            ->test(TwoFactor::class)
            ->dispatch('regenerateRecoveryCodes');

        $staff->refresh();
        $this->assertNull($staff->store_two_factor_secret);
        $this->assertNotSame($originalCodes, $staff->store_two_factor_pending_recovery_codes);

        Livewire::actingAs($staff)
            ->test(TwoFactor::class)
            ->dispatch('showRecoveryCodes')
            ->assertOk();
        $staff->refresh();
        $this->assertNull($staff->store_two_factor_secret);
        $this->assertNull($staff->store_two_factor_recovery_codes);

        Livewire::actingAs($staff)
            ->test(TwoFactor::class)
            ->dispatch('disableTwoFactorAuthentication');

        $staff->refresh();
        $this->assertNull($staff->store_two_factor_secret);
        $this->assertNull($staff->store_two_factor_pending_secret);
        $this->assertNull($staff->store_two_factor_pending_recovery_codes);
    }

    public function test_pending_enrolment_stays_unconfirmed_until_promotion_and_cancel_keeps_the_old_factor(): void
    {
        $this->configureShopperCpanel();
        config()->set('shopper.auth.2fa_enabled', true);
        Event::fake([TwoFactorAuthenticationEnabled::class]);

        $role = Role::query()->firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $staff = User::factory()->create(['email' => '2fa-pending-ui@example.com']);
        $staff->assignRole($role);
        $staff->saveStoreAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $staff->saveStoreAuthenticationRecoveryCodes(['confirmed-recovery']);
        $confirmedSecret = $staff->store_two_factor_secret;
        $confirmedCodes = $staff->store_two_factor_recovery_codes;
        session(['auth.password_confirmed_at' => time()]);
        StaffTwoFactor::markPassed($staff);

        Livewire::actingAs($staff)
            ->test(TwoFactor::class)
            ->dispatch('enableTwoFactorAuthentication')
            ->assertSee('Menunggu verifikasi')
            ->assertSee('Konfirmasi kode')
            ->assertSee('Batalkan pengaturan')
            ->assertSee(__('shopper::pages/auth.account.two_factor_enabled'))
            ->assertNotNotified(__('shopper::notifications.users_roles.two_factor_enabled'));

        Event::assertNotDispatched(TwoFactorAuthenticationEnabled::class);
        $staff->refresh();
        $this->assertSame($confirmedSecret, $staff->store_two_factor_secret);
        $this->assertSame($confirmedCodes, $staff->store_two_factor_recovery_codes);
        $this->assertNotNull($staff->store_two_factor_pending_secret);

        Livewire::actingAs($staff)
            ->test(TwoFactor::class)
            ->dispatch('cancelPendingStoreEnrolment');

        $staff->refresh();
        $this->assertNull($staff->store_two_factor_pending_secret);
        $this->assertNull($staff->store_two_factor_pending_recovery_codes);
        $this->assertSame($confirmedSecret, $staff->store_two_factor_secret);
        $this->assertSame($confirmedCodes, $staff->store_two_factor_recovery_codes);
        Event::assertNotDispatched(TwoFactorAuthenticationEnabled::class);

        StaffTwoFactor::markPassed($staff);
        Livewire::actingAs($staff)
            ->test(TwoFactor::class)
            ->dispatch('enableTwoFactorAuthentication');
        $pending = $staff->refresh()->store_two_factor_pending_secret;
        $this->assertNotNull($pending);

        StaffTwoFactor::markPassed($staff);
        Livewire::actingAs($staff)
            ->test(TwoFactor::class)
            ->dispatch('disableTwoFactorAuthentication');

        $staff->refresh();
        $this->assertNull($staff->store_two_factor_secret);
        $this->assertNull($staff->store_two_factor_recovery_codes);
        $this->assertSame($pending, $staff->store_two_factor_pending_secret);
    }

    public function test_overridden_order_livewire_components_keep_parent_on_listeners(): void
    {
        $summaryAttrs = array_map(
            static fn ($a): array => $a->getArguments(),
            (new ReflectionMethod(OrderSummary::class, 'refreshOrder'))->getAttributes(On::class),
        );
        $this->assertContains(['order.updated'], $summaryAttrs);

        $fulfillmentAttrs = array_map(
            static fn ($a): array => $a->getArguments(),
            (new ReflectionMethod(OrderFulfillment::class, 'refreshOrder'))->getAttributes(On::class),
        );
        $this->assertContains(['order.updated'], $fulfillmentAttrs);
        $this->assertContains(['order.shipping.created'], $fulfillmentAttrs);
    }
}
