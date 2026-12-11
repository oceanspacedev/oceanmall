<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Livewire\Shopper\SlideOvers\CreateTeamMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Shopper\Models\Permission;
use Shopper\Models\Role;
use Tests\TestCase;

/**
 * Inviting a team member is for administrators only (D-L3-001, review l3-r1).
 */
final class CpanelTeamInviteAdminOnlyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private Role $managerRole;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();

        foreach (['access_dashboard', 'view_users', 'access_setting'] as $permission) {
            Permission::query()->firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $adminRole = Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $this->managerRole = Role::query()->firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $this->managerRole->syncPermissions(['access_dashboard', 'view_users', 'access_setting']);

        $this->admin = User::factory()->create(['email' => 'invite-admin@example.com']);
        $this->admin->assignRole($adminRole);
        $this->manager = User::factory()->create(['email' => 'invite-manager@example.com']);
        $this->manager->assignRole($this->managerRole);
    }

    private function fill(Testable $component, string $email): Testable
    {
        return $component
            ->set('data.first_name', 'Invited')
            ->set('data.last_name', 'Staff')
            ->set('data.email', $email)
            ->set('data.password', 'Password123!x')
            ->set('data.role_id', $this->managerRole->id);
    }

    public function test_a_manager_cannot_open_the_invite_panel(): void
    {
        Livewire::actingAs($this->manager)
            ->test(CreateTeamMember::class)
            ->assertForbidden();
    }

    public function test_a_manager_cannot_store_an_invite_by_calling_the_action(): void
    {
        $panel = Livewire::actingAs($this->admin)->test(CreateTeamMember::class);

        $this->actingAs($this->manager);
        $this->fill($panel, 'manager-invite@example.com')
            ->call('store')
            ->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'manager-invite@example.com']);
    }

    public function test_an_administrator_can_invite_a_manager(): void
    {
        $this->fill(Livewire::actingAs($this->admin)->test(CreateTeamMember::class), 'admin-invite@example.com')
            ->call('store')
            ->assertHasNoErrors();

        $invited = User::query()->where('email', 'admin-invite@example.com')->sole();
        $this->assertTrue($invited->hasRole('manager'));
    }
}
