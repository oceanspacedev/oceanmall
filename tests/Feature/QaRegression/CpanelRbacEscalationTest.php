<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Livewire\Shopper\Pages\Settings\TeamRoles;
use App\Livewire\Shopper\Settings\TeamPermissions;
use App\Livewire\Shopper\Settings\UsersRole;
use App\Livewire\Shopper\SlideOvers\CreateTeamMember;
use App\Models\User;
use Database\Seeders\GranularPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Shopper\Models\Permission;
use Shopper\Models\Role;
use Tests\TestCase;

final class CpanelRbacEscalationTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admin_with_access_setting_cannot_escalate_permissions_or_tamper_roles(): void
    {
        $this->configureShopperCpanel();
        (new GranularPermissionsSeeder)->run();

        foreach (['access_dashboard', 'view_users', 'access_setting'] as $perm) {
            Permission::query()->firstOrCreate(['name' => $perm, 'guard_name' => 'web', 'can_be_removed' => false]);
        }

        $adminRole = Role::query()->firstOrCreate(
            ['name' => 'administrator', 'guard_name' => 'web'],
            ['display_name' => 'Administrator', 'can_be_removed' => false],
        );
        $managerRole = Role::query()->firstOrCreate(
            ['name' => 'manager', 'guard_name' => 'web'],
            ['display_name' => 'Manager', 'can_be_removed' => false],
        );
        $userRole = Role::query()->firstOrCreate(
            ['name' => 'user', 'guard_name' => 'web'],
            ['display_name' => 'User', 'can_be_removed' => false],
        );
        $financeRole = Role::query()->firstOrCreate(
            ['name' => 'finance_ops', 'guard_name' => 'web'],
            ['display_name' => 'Finance Ops', 'can_be_removed' => true],
        );
        $financeRole->givePermissionTo(['access_dashboard', 'finance.view_dashboard', 'orders.refund']);

        $managerRole->syncPermissions(['access_dashboard', 'view_users', 'access_setting']);

        $admin = User::factory()->create(['email' => 'rbac-admin@example.com']);
        $admin->assignRole($adminRole);

        $manager = User::factory()->create(['email' => 'rbac-manager@example.com']);
        $manager->assignRole($managerRole);

        $refundPerm = Permission::query()->where('name', 'orders.refund')->firstOrFail();
        $dashPerm = Permission::query()->where('name', 'access_dashboard')->firstOrFail();

        // 1) Non-admin cannot self-escalate own role by toggling orders.refund.
        Livewire::actingAs($manager)
            ->test(TeamPermissions::class, ['role' => $managerRole])
            ->call('togglePermission', $refundPerm->id)
            ->assertForbidden();

        $this->assertFalse($managerRole->fresh()->hasPermissionTo('orders.refund'));

        // 2) Non-admin cannot grant access_dashboard to customer `user` role. Since
        //    Shopper 2.12 the customer role's permissions cannot even be opened.
        $this->withoutExceptionHandling();
        $this->assertThrows(
            fn () => Livewire::actingAs($manager)
                ->test(TeamPermissions::class, ['role' => $userRole])
                ->call('togglePermission', $dashPerm->id),
            AuthorizationException::class,
        );
        $this->withExceptionHandling();

        $this->assertFalse($userRole->fresh()->hasPermissionTo('access_dashboard'));

        // 3) Non-admin cannot edit role details or create/generate permissions.
        //    Shopper 2.12 refuses to open the customer role's page at all.
        $this->withoutExceptionHandling();
        $this->assertThrows(
            fn () => Livewire::actingAs($manager)
                ->test(TeamRoles::class, ['role' => $userRole])
                ->set('data.name', 'user')
                ->set('data.display_name', 'Tampered')
                ->call('save'),
            AuthorizationException::class,
        );
        $this->withExceptionHandling();

        Livewire::actingAs($manager)
            ->test(TeamRoles::class, ['role' => $financeRole])
            ->set('data.display_name', 'Tampered')
            ->call('save')
            ->assertForbidden();

        $this->assertSame('Finance Ops', $financeRole->fresh()->display_name);

        $this->assertSame('User', $userRole->fresh()->display_name);

        Livewire::actingAs($manager)
            ->test(TeamRoles::class, ['role' => $financeRole])
            ->assertActionHidden('createPermission')
            ->assertActionHidden('generatePermissions');

        // Since Shopper 2.12 a non-admin cannot open the administrator role either.
        $this->withoutExceptionHandling();
        $this->assertThrows(
            fn () => Livewire::actingAs($manager)->test(TeamRoles::class, ['role' => $adminRole]),
            AuthorizationException::class,
        );
        $this->withExceptionHandling();

        // 4) Non-admin cannot mint a staff account in a higher-privileged role they lack permissions for.
        Livewire::actingAs($manager)
            ->test(CreateTeamMember::class)
            ->set('data.first_name', 'Escalated')
            ->set('data.last_name', 'Account')
            ->set('data.email', 'escalated@example.com')
            ->set('data.password', 'Password123!')
            ->set('data.role_id', $financeRole->id)
            ->call('store');

        $this->assertDatabaseMissing('users', ['email' => 'escalated@example.com']);

        // 4b) Non-admin cannot delete peer staff from the role's Users tab.
        $peer = User::factory()->create(['email' => 'rbac-peer@example.com']);
        $peer->assignRole($managerRole);

        Livewire::actingAs($manager)
            ->test(UsersRole::class, ['role' => $managerRole])
            ->assertTableActionHidden('delete', $peer)
            ->call('mountAction', 'delete', ['recordKey' => (string) $peer->getKey()])
            ->assertNotSet('mountedActions.0.name', 'delete');

        $this->assertDatabaseHas('users', ['id' => $peer->id]);

        // 5) Admin can remove a custom removable permission without Class Not Found fatal error,
        //    while built-in system permissions remain protected.
        $customPerm = Permission::query()->create([
            'name' => 'custom_qa_perm',
            'display_name' => 'Custom QA Perm',
            'group_name' => 'system',
            'guard_name' => 'web',
            'can_be_removed' => true,
        ]);

        Livewire::actingAs($admin)
            ->test(TeamPermissions::class, ['role' => $managerRole])
            ->call('removePermission', $refundPerm->id);

        $this->assertDatabaseHas('permissions', ['id' => $refundPerm->id]);

        Livewire::actingAs($admin)
            ->test(TeamPermissions::class, ['role' => $managerRole])
            ->call('removePermission', $customPerm->id);

        $this->assertDatabaseMissing('permissions', ['id' => $customPerm->id]);

        // 6) Admin can toggle permissions on manager role, but system role names remain immutable.
        Livewire::actingAs($admin)
            ->test(TeamPermissions::class, ['role' => $managerRole])
            ->call('togglePermission', $refundPerm->id);

        $this->assertTrue($managerRole->fresh()->hasPermissionTo('orders.refund'));

        Livewire::actingAs($admin)
            ->test(TeamRoles::class, ['role' => $managerRole])
            ->set('data.name', 'renamed_manager')
            ->set('data.display_name', 'Store Manager')
            ->call('save');

        $this->assertSame('manager', $managerRole->fresh()->name);
        $this->assertSame('Store Manager', $managerRole->fresh()->display_name);
    }
}
