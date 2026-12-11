<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Staff who must enrol in two-factor but have not reach only their own account
 * components from /cpanel/profile, through the real HTTP kernel and Livewire's
 * update endpoint (D-L3-004, review l3-r1).
 */
final class StaffTwoFactorSetupComponentsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var array<string, string> snapshot JSON by component name */
    private array $snapshots = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        config()->set('shopper.auth.require_two_factor', true);
        config()->set('shopper.auth.2fa_enabled', true);

        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['email' => 'unenrolled-admin@example.com']);
        $this->admin->assignRole(config('shopper.admin.roles.admin'));

        $html = (string) $this->actingAs($this->admin)->get(route('shopper.profile'))->assertOk()->getContent();
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);

        foreach ($matches[1] as $encoded) {
            $snapshot = html_entity_decode($encoded, ENT_QUOTES);
            $this->snapshots[(string) data_get(json_decode($snapshot, true), 'memo.name')] = $snapshot;
        }
    }

    /**
     * @param  list<array{path: string, method: string, params: list<mixed>}>  $calls
     */
    private function update(string $component, array $calls = []): TestResponse
    {
        $this->assertArrayHasKey($component, $this->snapshots, "{$component} is not rendered on /cpanel/profile");

        return $this->actingAs($this->admin)
            ->withHeader('X-Livewire', 'true')
            ->postJson('/livewire/update', [
                'components' => [[
                    'snapshot' => $this->snapshots[$component],
                    'updates' => new \stdClass,
                    'calls' => $calls,
                ]],
            ]);
    }

    public function test_a_slide_over_opened_from_the_profile_page_is_refused(): void
    {
        $this->update('slide-over-panel', [[
            'path' => '',
            'method' => 'openPanel',
            'params' => ['shopper-slide-overs.create-team-member'],
        ]])->assertForbidden();

        $this->assertSame(1, User::query()->count());
    }

    public function test_the_profile_pages_own_account_components_stay_usable(): void
    {
        $reachable = [];

        foreach (array_keys($this->snapshots) as $component) {
            if ($this->update($component)->status() === 200) {
                $reachable[] = $component;
            }
        }

        sort($reachable);
        $this->assertSame([
            'notifications',
            'shopper-account-index',
            'shopper-account.devices',
            'shopper-account.dropdown',
            'shopper-account.password',
            'shopper-account.profile',
            'shopper-account.two-factor',
            'shopper-locale-switcher',
            'sidebar',
        ], $reachable);
    }

    public function test_enrolled_staff_who_passed_the_factor_can_open_slide_overs(): void
    {
        $this->admin->forceFill(['store_two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP')])->save();

        $this->withSession(['cpanel.two_factor_passed' => (string) $this->admin->id, 'shopper.auth.user' => $this->admin->id])
            ->update('slide-over-panel', [[
                'path' => '',
                'method' => 'openPanel',
                'params' => ['shopper-slide-overs.create-team-member'],
            ]])
            ->assertOk();
    }
}
