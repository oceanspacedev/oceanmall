<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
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
    private function enable(): TestResponse
    {
        $response = $this->update($this->snapshots()['shopper-account.two-factor'], 'enableTwoFactorAuthentication')->assertOk();

        $this->assertNotNull($this->admin->refresh()->store_two_factor_secret);

        return $response;
    }

    /** @return array<string, string> the profile page's component snapshots by name */
    private function snapshots(): array
    {
        $html = (string) $this->withSession(['auth.password_confirmed_at' => time()])
            ->actingAs($this->admin)
            ->get(route('shopper.profile'))
            ->assertOk()
            ->getContent();

        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);

        return collect($matches[1])
            ->map(static fn (string $encoded): string => html_entity_decode($encoded, ENT_QUOTES))
            ->keyBy(static fn (string $json): string => (string) data_get(json_decode($json, true), 'memo.name'))
            ->all();
    }

    /**
     * @param  string|list<string>  $snapshots
     * @param  list<mixed>  $params
     */
    private function update(string|array $snapshots, ?string $method = null, array $params = []): TestResponse
    {
        $response = $this->withHeader('X-Livewire', 'true')
            ->postJson('/livewire/update', [
                'components' => array_map(static fn (string $snapshot): array => [
                    'snapshot' => $snapshot,
                    'updates' => new \stdClass,
                    'calls' => $method === null ? [] : [['path' => '', 'method' => $method, 'params' => $params]],
                ], (array) $snapshots),
            ]);
        $this->flushHeaders();

        return $response;
    }

    /** @return list<array<string, mixed>> */
    private function setupNoticeEvents(TestResponse $response): array
    {
        return collect($response->json('components.0.effects.dispatches'))
            ->where('name', 'two-factor-required')
            ->values()
            ->all();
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

    /** Every menu item leads back to the profile page until then: the page has to say so. */
    public function test_the_profile_page_says_why_the_menu_leads_back_to_it(): void
    {
        $notice = 'Menu lain terbuka setelah Autentikasi Dua Faktor aktif';

        $this->actingAs($this->admin)->followingRedirects()
            ->get(route('shopper.orders.index'))
            ->assertOk()
            ->assertSee($notice)
            ->assertSee('{ open: true }', false);

        // Enabling and disabling update only the component that owns the button.
        $enabled = $this->enable();
        $this->assertSame([['name' => 'two-factor-required', 'params' => ['required' => false]]], $this->setupNoticeEvents($enabled));

        $this->post(route('cpanel.two-factor.store'), ['code' => $this->code()]);
        $snapshots = $this->snapshots();
        $this->get(route('shopper.profile'))->assertOk()->assertSee('{ open: false }', false);
        $disabled = $this->update($snapshots['shopper-account.two-factor'], 'disableTwoFactorAuthentication')->assertOk();
        $this->assertSame([['name' => 'two-factor-required', 'params' => ['required' => true]]], $this->setupNoticeEvents($disabled));

        config()->set('shopper.auth.require_two_factor', false);
        $this->get(route('shopper.profile'))->assertOk()->assertDontSee($notice);
    }

    public function test_enabling_shows_the_qr_code_the_recovery_codes_and_the_way_to_the_code_screen(): void
    {
        $html = (string) $this->enable()->json('components.0.effects.html');

        $this->assertStringContainsString('<svg', $html);
        $this->assertStringContainsString($this->admin->getStoreAuthenticationRecoveryCodes()[0], $html);
        $this->assertStringContainsString(route('cpanel.two-factor.show'), $html);
        // Refused until a code is entered, so not offered.
        $this->assertStringNotContainsString('disableTwoFactorAuthentication', $html);
        $this->assertStringNotContainsString('regenerateRecoveryCodes', $html);
    }

    /** The refusal of the toast's own update covered the QR code with its raw text. */
    public function test_only_the_toast_may_update_between_enabling_and_the_code(): void
    {
        $snapshots = $this->snapshots();
        // As the browser does: enabling names the batch, the toast component asks for it.
        $batch = (string) $this->enable()->headers->get('X-Filament-Notifications');

        $toast = $this->update($snapshots['notifications'], 'pullNotifications', [[$batch]])->assertOk();
        $this->assertStringContainsString('masukkan kode 6 digit', (string) $toast->getContent());
        foreach (['shopper-account.profile', 'shopper-account.password', 'shopper-account.two-factor', 'shopper-account.devices'] as $name) {
            $this->update($snapshots[$name])->assertForbidden();
            $this->update([$snapshots['notifications'], $snapshots[$name]])->assertForbidden();
        }

        // A page request is no update, whatever header it sends.
        $this->withHeader('X-Livewire', 'true')->get(route('shopper.dashboard'))->assertRedirect(route('shopper.forbidden'));
        $this->flushHeaders();

        // Another session of the account has set nothing up: not even the toast.
        $this->flushSession();
        $this->actingAs($this->admin);
        $this->update($snapshots['notifications'])->assertForbidden();
    }
}
