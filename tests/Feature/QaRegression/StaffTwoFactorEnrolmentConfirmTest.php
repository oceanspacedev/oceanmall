<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Shopper saves the /cpanel store secret as soon as staff click "enable", with
 * no code asked. Required two-factor counts only once a code from that secret
 * was entered, so a QR code that was never scanned does not open /cpanel.
 */
final class StaffTwoFactorEnrolmentConfirmTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        config()->set('shopper.auth.require_two_factor', true);
        config()->set('shopper.auth.2fa_enabled', true);

        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['email' => 'enrol-admin@example.com']);
        $this->admin->assignRole(config('shopper.admin.roles.admin'));
    }

    /** Click "enable" on /cpanel/profile through the real kernel. */
    private function enable(): void
    {
        $html = (string) $this->withSession(['auth.password_confirmed_at' => time()])
            ->actingAs($this->admin)
            ->get(route('shopper.profile'))
            ->assertOk()
            ->getContent();

        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
        $snapshot = collect($matches[1])
            ->map(static fn (string $encoded): string => html_entity_decode($encoded, ENT_QUOTES))
            ->first(static fn (string $json): bool => data_get(json_decode($json, true), 'memo.name') === 'shopper-account.two-factor');
        $this->assertIsString($snapshot);

        $this->withHeader('X-Livewire', 'true')
            ->postJson('/livewire/update', [
                'components' => [[
                    'snapshot' => $snapshot,
                    'updates' => new \stdClass,
                    'calls' => [['path' => '', 'method' => 'enableTwoFactorAuthentication', 'params' => []]],
                ]],
            ])
            ->assertOk();
        $this->flushHeaders();

        $this->assertNotNull($this->admin->refresh()->store_two_factor_secret);
    }

    private function code(): string
    {
        return (new Google2FA)->getCurrentOtp(decrypt($this->admin->refresh()->store_two_factor_secret));
    }

    public function test_enabling_alone_does_not_satisfy_the_requirement(): void
    {
        $this->enable();

        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));
        $this->get(route('cpanel.two-factor.show'))
            ->assertOk()
            ->assertSee('<svg', false);

        $this->from(route('cpanel.two-factor.show'))
            ->post(route('cpanel.two-factor.store'), ['code' => '000000'])
            ->assertSessionHasErrors('code');
        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));

        $this->post(route('cpanel.two-factor.store'), ['code' => $this->code()])
            ->assertRedirect(route('shopper.dashboard'));
        $this->get(route('shopper.dashboard'))->assertOk();

        // Set up and confirmed: the challenge no longer shows the QR code.
        $this->get(route('cpanel.two-factor.show'))->assertRedirect(route('shopper.dashboard'));
    }

    /** An operator clears a lost factor; the session that passed the old one stays signed in. */
    public function test_a_replacement_secret_needs_a_code_from_it_although_the_session_passed_the_old_one(): void
    {
        $this->enable();
        $this->post(route('cpanel.two-factor.store'), ['code' => $this->code()])
            ->assertRedirect(route('shopper.dashboard'));
        $this->get(route('shopper.dashboard'))->assertOk();
        $old = decrypt($this->admin->refresh()->store_two_factor_secret);

        $this->admin->forceFill(['store_two_factor_secret' => null, 'store_two_factor_recovery_codes' => null])->save();
        $this->enable();

        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));
        $this->get(route('cpanel.two-factor.show'))->assertOk()->assertSee('<svg', false);
        $this->from(route('cpanel.two-factor.show'))
            ->post(route('cpanel.two-factor.store'), ['code' => (new Google2FA)->getCurrentOtp($old)])
            ->assertSessionHasErrors('code');

        $this->post(route('cpanel.two-factor.store'), ['code' => $this->code()])
            ->assertRedirect(route('shopper.dashboard'));
        $this->get(route('shopper.dashboard'))->assertOk();
    }

    /** The recovery codes are on screen after enabling: they prove nothing was scanned. */
    public function test_a_recovery_code_does_not_finish_enrolment(): void
    {
        $this->enable();
        $recovery = $this->admin->refresh()->getStoreAuthenticationRecoveryCodes()[0];

        $this->from(route('cpanel.two-factor.show'))
            ->post(route('cpanel.two-factor.store'), ['code' => $recovery])
            ->assertSessionHasErrors('code');
        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));
        $this->assertContains($recovery, $this->admin->refresh()->getStoreAuthenticationRecoveryCodes());

        $this->post(route('cpanel.two-factor.store'), ['code' => $this->code()])
            ->assertRedirect(route('shopper.dashboard'));

        // Once set up, a later session may still use the recovery code.
        $this->flushSession();
        $this->actingAs($this->admin);
        $this->post(route('cpanel.two-factor.store'), ['code' => $recovery])
            ->assertRedirect(route('shopper.dashboard'));
        $this->get(route('shopper.dashboard'))->assertOk();
    }
}
