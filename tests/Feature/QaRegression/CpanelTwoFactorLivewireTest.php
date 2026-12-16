<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Livewire\Shopper\Account\TwoFactor;
use App\Livewire\Shopper\OrderFulfillment;
use App\Livewire\Shopper\OrderSummary;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Attributes\On;
use Livewire\Livewire;
use ReflectionMethod;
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
            ->dispatch('enableTwoFactorAuthentication');

        $staff->refresh();
        $this->assertNotNull($staff->store_two_factor_secret);
        $this->assertNotNull($staff->store_two_factor_recovery_codes);
        $originalCodes = $staff->store_two_factor_recovery_codes;

        Livewire::actingAs($staff)
            ->test(TwoFactor::class)
            ->dispatch('regenerateRecoveryCodes');

        $staff->refresh();
        $this->assertNotSame($originalCodes, $staff->store_two_factor_recovery_codes);

        Livewire::actingAs($staff)
            ->test(TwoFactor::class)
            ->dispatch('disableTwoFactorAuthentication');

        $staff->refresh();
        $this->assertNull($staff->store_two_factor_secret);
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
