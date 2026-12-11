<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Models\User;
use App\Support\StaffTwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Fortify;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Shopper\Livewire\Pages\Auth\Login;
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

        $this->clickProfileAction($html, 'enableTwoFactorAuthentication');

        $this->admin->refresh();
        $this->assertNotNull($this->admin->getAttribute('store_two_factor_pending_secret'));
    }

    private function snapshot(string $html, string $name): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
        $snapshot = collect($matches[1])->map(fn ($s) => html_entity_decode($s, ENT_QUOTES))
            ->first(fn ($s) => data_get(json_decode($s, true), 'memo.name') === $name);
        $this->assertIsString($snapshot);

        return $snapshot;
    }

    private function clickProfileAction(string $html, string $event): void
    {
        $snapshot = $this->snapshot($html, 'shopper-account.two-factor');
        $this->assertStringContainsString("startConfirmingPassword('$event')", html_entity_decode($html, ENT_QUOTES));
        $click = $this->withHeader('X-Livewire', 'true')->postJson('/livewire/update', [
            'components' => [[
                'snapshot' => $snapshot, 'updates' => new \stdClass,
                'calls' => [['path' => '', 'method' => 'startConfirmingPassword', 'params' => [$event]]],
            ]],
        ])->assertOk()->json('components.0');
        $this->assertSame($event, $click['effects']['dispatches'][0]['name']);

        $this->withHeader('X-Livewire', 'true')
            ->postJson('/livewire/update', [
                'components' => [[
                    'snapshot' => $click['snapshot'],
                    'updates' => new \stdClass,
                    'calls' => [['path' => '', 'method' => '__dispatch', 'params' => [$event, []]]],
                ]],
            ])
            ->assertOk();
        $this->flushHeaders();

    }

    private function code(): string
    {
        return $this->otp($this->provisionedSecret());
    }

    public function test_enabling_alone_does_not_satisfy_the_requirement(): void
    {
        $this->enable();

        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));
        $this->get(route('shopper.profile'))->assertOk()->assertSee('shopper-account.two-factor', false);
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

    public function test_a_new_store_recovery_code_does_not_finish_enrolment_even_in_a_fresh_session(): void
    {
        $this->enable();
        $recovery = $this->provisionedRecoveryCode();
        $grant = session(StaffTwoFactor::ENROLMENT_KEY);

        $this->from(route('cpanel.two-factor.show'))
            ->post(route('cpanel.two-factor.store'), ['code' => $recovery])
            ->assertSessionHasErrors('code');
        $this->assertNull($this->admin->refresh()->store_two_factor_secret);
        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));

        $this->flushSession();
        $this->actingAs($this->admin);

        $this->from(route('cpanel.two-factor.show'))
            ->post(route('cpanel.two-factor.store'), ['code' => $recovery])
            ->assertSessionHasErrors('code');
        $this->assertNull($this->admin->refresh()->store_two_factor_secret);
        $this->get(route('cpanel.two-factor.show'))
            ->assertOk()
            ->assertDontSee('<svg', false);
        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));

        $this->from(route('cpanel.two-factor.show'))
            ->post(route('cpanel.two-factor.store'), ['code' => $this->otp($this->provisionedSecret())])
            ->assertSessionHasErrors('code');
        $this->assertNull($this->admin->refresh()->store_two_factor_secret);
        $this->assertNotNull($this->admin->getAttribute('store_two_factor_pending_secret'));

        $this->withSession([StaffTwoFactor::ENROLMENT_KEY => $grant])
            ->post(route('cpanel.two-factor.store'), ['code' => $this->otp($this->provisionedSecret())])
            ->assertRedirect(route('shopper.dashboard'));
        $this->admin->refresh();
        $this->assertNotNull($this->admin->store_two_factor_secret);
        $this->assertNull($this->admin->getAttribute('store_two_factor_pending_secret'));
        $this->get(route('shopper.dashboard'))->assertOk();
    }

    public function test_an_existing_factor_does_not_confirm_the_newly_provisioned_store_secret(): void
    {
        $fortifySecret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $this->admin->forceFill([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt($fortifySecret),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['fortify-recovery-one'])),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($this->admin)
            ->post(route('cpanel.two-factor.store'), ['code' => 'fortify-recovery-one'])
            ->assertRedirect();

        $this->enable();
        $pendingSecret = $this->provisionedSecret();
        $this->assertNull($this->admin->refresh()->store_two_factor_secret);

        $this->from(route('cpanel.two-factor.show'))
            ->post(route('cpanel.two-factor.store'), ['code' => $this->provisionedRecoveryCode()])
            ->assertSessionHasErrors('code');
        $this->assertNull($this->admin->refresh()->store_two_factor_secret);

        $this->post(route('cpanel.two-factor.store'), ['code' => $this->otp($fortifySecret)])
            ->assertRedirect(route('shopper.dashboard'));
        $this->get(route('shopper.dashboard'))->assertOk();
        $this->admin->refresh();
        $this->assertNull($this->admin->store_two_factor_secret);
        $this->assertNotNull($this->admin->getAttribute('store_two_factor_pending_secret'));

        $html = (string) $this->get(route('shopper.profile'))->assertOk()->assertSee('Konfirmasi kode')
            ->assertSee(route('cpanel.two-factor.show'))->getContent();
        $this->withHeader('X-Livewire', 'true')->postJson('/livewire/update', [
            'components' => [['snapshot' => $this->snapshot($html, 'slide-over-panel'), 'updates' => new \stdClass, 'calls' => []]],
        ])->assertOk();
        $this->flushHeaders();
        $this->get(route('cpanel.two-factor.show'))->assertOk()->assertViewIs('cpanel.two-factor-challenge')->assertSee('<svg', false);
        $this->post(route('cpanel.two-factor.store'), ['code' => $this->otp($pendingSecret)])
            ->assertRedirect(route('shopper.dashboard'));
        $this->admin->refresh();
        $this->assertNotNull($this->admin->store_two_factor_secret);
        $this->assertNull($this->admin->getAttribute('store_two_factor_pending_secret'));
        $this->get(route('shopper.dashboard'))->assertOk();
    }

    public function test_replacing_a_confirmed_store_secret_waits_for_the_new_authenticator_code(): void
    {
        $oldSecret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $this->admin->forceFill([
            'store_two_factor_secret' => encrypt($oldSecret),
            'store_two_factor_recovery_codes' => encrypt(json_encode(['old-recovery-one'])),
        ])->save();
        $oldCipher = $this->admin->store_two_factor_secret;

        $this->withSession([
            StaffTwoFactor::SESSION_KEY => (string) $this->admin->id,
            'shopper.auth.user' => $this->admin->id,
        ]);
        $this->enable();

        $grant = session(StaffTwoFactor::ENROLMENT_KEY);
        $this->assertSame($oldCipher, $this->admin->refresh()->store_two_factor_secret);

        $this->post(route('cpanel.two-factor.store'), ['code' => 'old-recovery-one'])
            ->assertRedirect(route('shopper.dashboard'));
        $this->get(route('shopper.dashboard'))->assertOk();
        $this->assertSame($oldCipher, $this->admin->refresh()->store_two_factor_secret);
        $this->assertNotNull($this->admin->getAttribute('store_two_factor_pending_secret'));

        $this->flushSession();
        $this->actingAs($this->admin);

        $this->post(route('cpanel.two-factor.store'), ['code' => $this->otp($oldSecret)])
            ->assertRedirect(route('shopper.dashboard'));
        $this->get(route('shopper.dashboard'))->assertOk();
        $this->assertSame($oldCipher, $this->admin->refresh()->store_two_factor_secret);

        $this->flushSession();
        $this->actingAs($this->admin);

        $this->get(route('cpanel.two-factor.show'))
            ->assertOk()
            ->assertDontSee('<svg', false)
            ->assertSee('autentikator yang sudah aktif', false);
        $this->from(route('cpanel.two-factor.show'))
            ->post(route('cpanel.two-factor.store'), ['code' => $this->otp($this->provisionedSecret())])
            ->assertSessionHasErrors('code');
        $this->assertSame($oldCipher, $this->admin->refresh()->store_two_factor_secret);
        $this->assertNotNull($this->admin->getAttribute('store_two_factor_pending_secret'));

        $this->withSession([StaffTwoFactor::ENROLMENT_KEY => $grant])
            ->post(route('cpanel.two-factor.store'), ['code' => $this->otp($this->provisionedSecret())])
            ->assertRedirect(route('shopper.dashboard'));
        $this->admin->refresh();
        $this->assertNotSame($oldCipher, $this->admin->store_two_factor_secret);
        $this->assertNull($this->admin->getAttribute('store_two_factor_pending_secret'));
    }

    public function test_a_password_only_cpanel_login_does_not_confirm_or_pass_a_pending_store_secret(): void
    {
        $this->enable();

        $this->post(route('shopper.logout'))->assertRedirect();
        $this->assertGuest();

        Livewire::test(Login::class)
            ->set('data.email', $this->admin->email)
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs($this->admin);
        $this->admin->refresh();
        $this->assertNull($this->admin->store_two_factor_secret);
        $this->assertNotNull($this->admin->store_two_factor_pending_secret);
        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));
    }

    public function test_unconfirmed_enrolment_does_not_let_the_profile_open_a_slide_over(): void
    {
        $this->enable();

        $html = (string) $this->get(route('shopper.profile'))->assertOk()->getContent();
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
        $snapshot = collect($matches[1])
            ->map(static fn (string $encoded): string => html_entity_decode($encoded, ENT_QUOTES))
            ->first(static fn (string $json): bool => data_get(json_decode($json, true), 'memo.name') === 'slide-over-panel');
        $this->assertIsString($snapshot);

        $this->withHeader('X-Livewire', 'true')
            ->postJson('/livewire/update', [
                'components' => [[
                    'snapshot' => $snapshot,
                    'updates' => new \stdClass,
                    'calls' => [[
                        'path' => '',
                        'method' => 'openPanel',
                        'params' => ['shopper-slide-overs.create-team-member'],
                    ]],
                ]],
            ])
            ->assertForbidden();
        $this->flushHeaders();
    }

    public function test_a_fresh_password_session_does_not_see_or_promote_another_sessions_pending_secret(): void
    {
        $oldSecret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $this->admin->forceFill([
            'store_two_factor_secret' => encrypt($oldSecret),
            'store_two_factor_recovery_codes' => encrypt(json_encode(['old-recovery-one'])),
        ])->save();
        $oldCipher = $this->admin->store_two_factor_secret;

        $this->withSession([
            StaffTwoFactor::SESSION_KEY => (string) $this->admin->id,
            'shopper.auth.user' => $this->admin->id,
        ]);
        $this->enable();

        $this->get(route('cpanel.two-factor.show'))->assertOk()->assertSee('<svg', false);
        $this->get(route('shopper.profile'))
            ->assertOk()
            ->assertSee('Menunggu verifikasi', false)
            ->assertSee('Konfirmasi kode', false)
            ->assertSee('Batalkan pengaturan', false);

        $this->flushSession();
        $this->actingAs($this->admin)->withSession(['shopper.auth.user' => $this->admin->id]);

        session()->put('shopper.auth.user', $this->admin->id);
        $this->assertNull($this->admin->pendingStoreAuthenticationQrCodeSvg());

        $this->get(route('cpanel.two-factor.show'))
            ->assertOk()
            ->assertDontSee('<svg', false)
            ->assertSee('autentikator yang sudah aktif', false)
            ->assertDontSee('Konfirmasi kode', false);
        $this->from(route('cpanel.two-factor.show'))
            ->post(route('cpanel.two-factor.store'), ['code' => $this->otp($this->provisionedSecret())])
            ->assertSessionHasErrors('code');
        $this->assertSame($oldCipher, $this->admin->refresh()->store_two_factor_secret);

        $this->post(route('cpanel.two-factor.store'), ['code' => $this->otp($oldSecret)])
            ->assertRedirect(route('shopper.dashboard'));
        $this->get(route('shopper.profile'))
            ->assertOk()
            ->assertSee('Menunggu verifikasi', false)
            ->assertSee('tidak menampilkan kode rahasianya', false)
            ->assertDontSee('Konfirmasi kode', false)
            ->assertSee(__('shopper::pages/auth.account.two_factor_enabled'), false);
    }

    public function test_cancel_setup_keeps_the_confirmed_factor_and_the_enrolment_session_cannot_open_the_panel(): void
    {
        $oldSecret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $this->admin->forceFill([
            'store_two_factor_secret' => encrypt($oldSecret),
            'store_two_factor_recovery_codes' => encrypt(json_encode(['old-recovery-one'])),
        ])->save();
        $oldCipher = $this->admin->store_two_factor_secret;
        $oldCodes = $this->admin->store_two_factor_recovery_codes;

        $this->withSession([
            StaffTwoFactor::SESSION_KEY => (string) $this->admin->id,
            'shopper.auth.user' => $this->admin->id,
        ]);
        $this->enable();

        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));
        $profile = $this->get(route('shopper.profile'))->assertOk();
        $html = (string) $profile->getContent();
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
        $snapshots = [];
        foreach ($matches[1] as $encoded) {
            $snapshot = html_entity_decode($encoded, ENT_QUOTES);
            $snapshots[(string) data_get(json_decode($snapshot, true), 'memo.name')] = $snapshot;
        }

        $this->assertArrayHasKey('slide-over-panel', $snapshots);
        $this->withHeader('X-Livewire', 'true')
            ->postJson('/livewire/update', [
                'components' => [[
                    'snapshot' => $snapshots['slide-over-panel'],
                    'updates' => new \stdClass,
                    'calls' => [[
                        'path' => '',
                        'method' => 'openPanel',
                        'params' => ['shopper-slide-overs.create-team-member'],
                    ]],
                ]],
            ])
            ->assertForbidden();
        $this->flushHeaders();

        $this->clickProfileAction($html, 'cancelPendingStoreEnrolment');

        $this->admin->refresh();
        $this->assertNull($this->admin->store_two_factor_pending_secret);
        $this->assertNull($this->admin->store_two_factor_pending_recovery_codes);
        $this->assertSame($oldCipher, $this->admin->store_two_factor_secret);
        $this->assertSame($oldCodes, $this->admin->store_two_factor_recovery_codes);
    }

    public function test_a_confirmed_store_factor_does_not_accept_an_unconfirmed_fortify_recovery_code(): void
    {
        $storeSecret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $this->admin->forceFill([
            'store_two_factor_secret' => encrypt($storeSecret),
            'store_two_factor_recovery_codes' => encrypt(json_encode(['store-recovery'])),
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt('KRSXG5CTMVRXEZLUKRSXG5CTMVRXEZLU'),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['fortify-unconfirmed'])),
            'two_factor_confirmed_at' => null,
        ])->save();
        $fortifyCodes = $this->admin->two_factor_recovery_codes;

        $this->actingAs($this->admin)
            ->withSession(['shopper.auth.user' => $this->admin->id])
            ->from(route('cpanel.two-factor.show'))
            ->post(route('cpanel.two-factor.store'), ['code' => 'fortify-unconfirmed'])
            ->assertSessionHasErrors('code');

        $this->assertSame($fortifyCodes, $this->admin->refresh()->two_factor_recovery_codes);
        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));

        $this->post(route('cpanel.two-factor.store'), ['code' => 'store-recovery'])
            ->assertRedirect(route('shopper.dashboard'));
        $this->get(route('shopper.dashboard'))->assertOk();
    }

    public function test_pending_only_enrolment_overrides_a_stale_pass_marker_for_http_and_livewire(): void
    {
        $this->admin->forceFill([
            'store_two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'),
            'store_two_factor_recovery_codes' => encrypt(json_encode(['keep-me'])),
        ])->save();

        $this->actingAs($this->admin)
            ->withSession([
                StaffTwoFactor::SESSION_KEY => (string) $this->admin->id,
                'shopper.auth.user' => $this->admin->id,
            ])
            ->get(route('shopper.dashboard'))
            ->assertOk();

        $html = (string) $this->get(route('shopper.profile'))->assertOk()->getContent();
        // The other session removed the factor and started enrolment. This
        // client still presents the old user-id pass marker.
        $this->admin->forceFill([
            'store_two_factor_secret' => null,
            'store_two_factor_recovery_codes' => null,
            'store_two_factor_pending_secret' => encrypt('KRSXG5CTMVRXEZLUKRSXG5CTMVRXEZLU'),
            'store_two_factor_pending_recovery_codes' => encrypt(json_encode(['pending-only-code'])),
        ])->save();

        $this->withSession([
            StaffTwoFactor::SESSION_KEY => (string) $this->admin->id,
            'shopper.auth.user' => $this->admin->id,
            'auth.password_confirmed_at' => time(),
        ])->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));

        $this->get(route('cpanel.two-factor.show'))->assertOk()->assertDontSee('<svg', false);

        $this->get(route('shopper.profile'))->assertRedirect(route('cpanel.two-factor.show'));
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
        $snapshots = [];
        foreach ($matches[1] as $encoded) {
            $snapshot = html_entity_decode($encoded, ENT_QUOTES);
            $snapshots[(string) data_get(json_decode($snapshot, true), 'memo.name')] = $snapshot;
        }

        $this->withHeader('X-Livewire', 'true')
            ->postJson('/livewire/update', [
                'components' => [[
                    'snapshot' => $snapshots['slide-over-panel'],
                    'updates' => new \stdClass,
                    'calls' => [[
                        'path' => '',
                        'method' => 'openPanel',
                        'params' => ['shopper-slide-overs.create-team-member'],
                    ]],
                ]],
            ])
            ->assertForbidden();
        $this->flushHeaders();

        $this->withHeader('X-Livewire', 'true')
            ->postJson('/livewire/update', [
                'components' => [[
                    'snapshot' => $snapshots['shopper-account.two-factor'],
                    'updates' => new \stdClass,
                    'calls' => [[
                        'path' => '',
                        'method' => 'showRecoveryCodes',
                        'params' => [],
                    ]],
                ]],
            ])
            ->assertForbidden();
        $this->flushHeaders();
    }

    public function test_superseded_and_expired_grants_cannot_act_on_the_current_attempt(): void
    {
        $this->admin->forceFill([
            'two_factor_secret' => encrypt((new Google2FA)->generateSecretKey()),
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => encrypt(json_encode(['first', 'second'])),
        ])->save();
        $this->actingAs($this->admin)->post(route('cpanel.two-factor.store'), ['code' => 'first'])->assertRedirect();
        $this->enable();
        $first = session(StaffTwoFactor::ENROLMENT_KEY);
        $html = (string) $this->get(route('shopper.profile'))->assertOk()->getContent();
        $snapshot = $this->snapshot($html, 'shopper-account.two-factor');
        $this->flushSession();
        $this->actingAs($this->admin)->post(route('cpanel.two-factor.store'), ['code' => 'second'])->assertRedirect();
        $this->enable();
        $second = session(StaffTwoFactor::ENROLMENT_KEY);
        $pending = $this->admin->store_two_factor_pending_secret;
        $this->assertNotSame($first, $second);

        foreach ([$first, $second] as $i => $grant) {
            if ($i === 1) {
                $this->travel(1)->days();
            }
            $this->withSession([StaffTwoFactor::ENROLMENT_KEY => $grant, 'auth.password_confirmed_at' => time()])
                ->get(route('shopper.profile'))->assertRedirect(route('cpanel.two-factor.show'));
            $this->get(route('cpanel.two-factor.show'))->assertOk()->assertDontSee('<svg', false);
            $this->assertNull($this->admin->pendingStoreAuthenticationQrCodeSvg());
            $this->post(route('cpanel.two-factor.store'), ['code' => $this->code()])->assertSessionHasErrors('code');
            $this->withHeader('X-Livewire', 'true')->postJson('/livewire/update', [
                'components' => [['snapshot' => $snapshot, 'updates' => new \stdClass,
                    'calls' => [['path' => '', 'method' => 'cancelPendingStoreEnrolment', 'params' => []]]]],
            ])->assertForbidden();
            $this->flushHeaders();
            $this->assertSame($pending, $this->admin->refresh()->store_two_factor_pending_secret);
        }
        // Even the current session cannot cancel B using a card rendered for A.
        $this->travelBack();
        $this->withSession([StaffTwoFactor::ENROLMENT_KEY => $second])
            ->withHeader('X-Livewire', 'true')->postJson('/livewire/update', [
                'components' => [['snapshot' => $snapshot, 'updates' => new \stdClass,
                    'calls' => [['path' => '', 'method' => 'cancelPendingStoreEnrolment', 'params' => []]]]],
            ])->assertForbidden();
        $this->assertSame($pending, $this->admin->refresh()->store_two_factor_pending_secret);
    }

    public function test_lost_first_time_grant_can_restart_with_password_but_not_recover_the_old_qr(): void
    {
        $this->enable();
        $first = session(StaffTwoFactor::ENROLMENT_KEY);
        $old = $this->admin->store_two_factor_pending_secret;
        $this->travel(16)->minutes();
        $this->get(route('shopper.profile'))->assertRedirect(route('cpanel.two-factor.show'));
        $page = $this->get(route('cpanel.two-factor.show'))->assertSee(route('cpanel.two-factor.restart'))->assertDontSee('<svg', false);
        preg_match('/name="attempt" value="([a-f0-9]{64})"/', $page->getContent(), $matches);
        $this->assertArrayHasKey(1, $matches);
        $restart = ['attempt' => $matches[1], 'password' => 'password'];
        $this->post(route('cpanel.two-factor.restart'), ['password' => 'wrong'] + $restart)->assertSessionHasErrors('password');
        $this->assertSame($old, $this->admin->refresh()->store_two_factor_pending_secret);
        $this->post(route('cpanel.two-factor.restart'), $restart)->assertRedirect(route('shopper.profile'));
        $this->assertNotSame($old, $this->admin->refresh()->store_two_factor_pending_secret);
        $new = $this->admin->store_two_factor_pending_secret;
        $this->post(route('cpanel.two-factor.restart'), $restart)->assertRedirect(route('shopper.forbidden'));
        $this->assertSame($new, $this->admin->refresh()->store_two_factor_pending_secret);
        $this->get(route('shopper.profile'))->assertSee('Konfirmasi kode');
        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));
        $this->post(route('cpanel.two-factor.store'), ['code' => $this->code()])->assertSessionHasNoErrors()->assertRedirect(route('shopper.dashboard'));
        $this->assertNull($this->admin->refresh()->store_two_factor_pending_secret);
        $this->withSession([StaffTwoFactor::SESSION_KEY => null, StaffTwoFactor::ENROLMENT_KEY => $first])
            ->get(route('shopper.profile'))->assertRedirect(route('cpanel.two-factor.show'));
        $this->post(route('cpanel.two-factor.restart'), $restart)->assertRedirect(route('shopper.forbidden'));
        $this->assertNull($this->admin->refresh()->store_two_factor_pending_secret);
    }

    private function provisionedRecoveryCode(): string
    {
        $user = $this->admin->refresh();
        $codes = $user->getStoreAuthenticationRecoveryCodes();

        if ($codes === null || $codes === []) {
            $raw = $user->getAttribute('store_two_factor_pending_recovery_codes');
            $this->assertIsString($raw);
            $decoded = json_decode(decrypt($raw), true);
            $this->assertIsArray($decoded);
            $codes = $decoded;
        }

        $this->assertNotEmpty($codes);

        return $codes[0];
    }

    private function provisionedSecret(): string
    {
        $user = $this->admin->refresh();
        $cipher = $user->getAttribute('store_two_factor_pending_secret') ?: $user->store_two_factor_secret;
        $this->assertIsString($cipher);

        return decrypt($cipher);
    }

    private function otp(string $secret): string
    {
        return (new Google2FA)->getCurrentOtp($secret);
    }
}
