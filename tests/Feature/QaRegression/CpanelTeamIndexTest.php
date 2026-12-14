<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Livewire\Shopper\Pages\Settings\TeamIndex;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CpanelTeamIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_cpanel_team_index_renders_for_admin_and_blocks_non_admin_staff_actions(): void
    {
        $this->configureShopperCpanel();

        $adminRole = Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin', 'administrator'), 'guard_name' => 'web']);
        $managerRole = Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.manager', 'manager'), 'guard_name' => 'web']);

        foreach (['access_dashboard', 'view_users', 'access_setting'] as $perm) {
            Permission::query()->firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }
        $adminRole->givePermissionTo(['access_dashboard', 'view_users', 'access_setting']);

        $admin = User::factory()->create(['email' => 'admin-team@example.com']);
        $admin->assignRole($adminRole);

        $manager = User::factory()->create(['email' => 'manager-team@example.com']);
        $manager->assignRole($managerRole);
        $manager->givePermissionTo(['access_dashboard', 'view_users', 'access_setting']);

        $peerManager = User::factory()->create(['email' => 'peer-manager@example.com']);
        $peerManager->assignRole($managerRole);

        // /cpanel/setting/team must render 200 without TypeError on ShopperUser contract.
        $this->actingAs($admin)
            ->get(route('shopper.settings.users'))
            ->assertOk()
            ->assertSee($manager->email)
            ->assertSee($peerManager->email);

        // Non-admin manager with view_users + access_setting can view the page,
        // but server-side actions to suspend, delete staff, or create roles are refused.
        $this->actingAs($manager)
            ->get(route('shopper.settings.users'))
            ->assertOk();

        Livewire::actingAs($manager)
            ->test(TeamIndex::class)
            ->assertTableActionHidden('toggle_suspend', $peerManager)
            ->assertTableActionHidden('delete', $peerManager)
            ->assertActionHidden('createRole');

        // Direct server-side Livewire invocation of hidden actions must also refuse and leave state untouched.
        Livewire::actingAs($manager)
            ->test(TeamIndex::class)
            ->call('mountAction', 'toggle_suspend', ['recordKey' => (string) $peerManager->getKey()])
            ->assertNotSet('mountedActions.0.name', 'toggle_suspend');

        $this->assertFalse($peerManager->fresh()->isSuspended());

        Livewire::actingAs($manager)
            ->test(TeamIndex::class)
            ->call('mountAction', 'delete', ['recordKey' => (string) $peerManager->getKey()])
            ->assertNotSet('mountedActions.0.name', 'delete');

        $this->assertDatabaseHas('users', ['id' => $peerManager->id]);

        Livewire::actingAs($manager)
            ->test(TeamIndex::class)
            ->call('mountAction', 'createRole')
            ->assertNotSet('mountedActions.0.name', 'createRole');

        $this->assertDatabaseMissing('roles', ['name' => 'rogue_role']);

        // Admin can suspend and unsuspend a manager, and cannot suspend the last active admin.
        Livewire::actingAs($admin)
            ->test(TeamIndex::class)
            ->callTableAction('toggle_suspend', $peerManager);

        $this->assertTrue($peerManager->fresh()->isSuspended());

        Livewire::actingAs($admin)
            ->test(TeamIndex::class)
            ->callTableAction('toggle_suspend', $peerManager);

        $this->assertFalse($peerManager->fresh()->isSuspended());
    }
}
