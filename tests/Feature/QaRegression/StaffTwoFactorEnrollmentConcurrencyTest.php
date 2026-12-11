<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Livewire\Shopper\Account\TwoFactor;
use App\Models\User;
use App\Support\StaffTwoFactor;
use App\Support\StaffTwoFactorRowLocked;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Shopper\Events\TwoFactor\TwoFactorAuthenticationEnabled;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Same-connection interleaving of the locked mutation. SQLite compiles
 * lockForUpdate to an empty string, so these tests do not run two PostgreSQL
 * transactions against one row. They do exercise the conditional update and
 * the rule that confirmed credentials are not restored from a pre-lock copy.
 */
final class StaffTwoFactorEnrollmentConcurrencyTest extends TestCase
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
        $this->admin = User::factory()->create(['email' => 'enrol-lock@example.com']);
        $this->admin->assignRole(config('shopper.admin.roles.admin'));
    }

    public function test_enable_does_not_write_back_recovery_codes_changed_under_the_lock(): void
    {
        $this->admin->saveStoreAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $this->admin->saveStoreAuthenticationRecoveryCodes(['original-code']);
        $confirmedSecret = $this->admin->store_two_factor_secret;
        $replaced = encrypt(json_encode(['consumed-by-other-request']));

        Event::listen(StaffTwoFactorRowLocked::class, function (StaffTwoFactorRowLocked $event) use ($replaced): void {
            User::query()->whereKey($event->user->getKey())->update([
                'store_two_factor_recovery_codes' => $replaced,
            ]);
        });

        session(['auth.password_confirmed_at' => time()]);
        StaffTwoFactor::markPassed($this->admin);
        Livewire::actingAs($this->admin)
            ->test(TwoFactor::class)
            ->dispatch('enableTwoFactorAuthentication');

        $this->admin->refresh();
        $this->assertSame($confirmedSecret, $this->admin->store_two_factor_secret);
        $this->assertSame($replaced, $this->admin->store_two_factor_recovery_codes);
        $this->assertNotNull($this->admin->store_two_factor_pending_secret);
    }

    public function test_confirmation_does_not_restore_a_pending_secret_cleared_under_the_lock(): void
    {
        $this->enable();
        $confirmed = $this->admin->store_two_factor_secret;
        Event::fake([TwoFactorAuthenticationEnabled::class]);

        Event::listen(StaffTwoFactorRowLocked::class, function (StaffTwoFactorRowLocked $event): void {
            User::query()->whereKey($event->user->getKey())->update([
                'store_two_factor_pending_secret' => null,
                'store_two_factor_pending_recovery_codes' => null,
            ]);
        });

        $this->from(route('cpanel.two-factor.show'))
            ->post(route('cpanel.two-factor.store'), ['code' => $this->otp($this->pendingSecret())])
            ->assertSessionHasErrors('code');

        $this->admin->refresh();
        $this->assertSame($confirmed, $this->admin->store_two_factor_secret);
        $this->assertNull($this->admin->store_two_factor_pending_secret);
        $this->assertNull($this->admin->store_two_factor_pending_recovery_codes);
        Event::assertNotDispatched(TwoFactorAuthenticationEnabled::class);
    }

    public function test_confirmation_does_not_promote_a_pending_secret_superseded_under_the_lock(): void
    {
        $this->enable();
        $confirmed = $this->admin->store_two_factor_secret;
        Event::fake([TwoFactorAuthenticationEnabled::class]);
        $replacement = encrypt('NB2W45DFOIKZGY2SNB2W45DFOIKZGY2S');
        $replacementCodes = encrypt(json_encode(['other-attempt']));

        Event::listen(StaffTwoFactorRowLocked::class, function (StaffTwoFactorRowLocked $event) use ($replacement, $replacementCodes): void {
            User::query()->whereKey($event->user->getKey())->update([
                'store_two_factor_pending_secret' => $replacement,
                'store_two_factor_pending_recovery_codes' => $replacementCodes,
            ]);
        });

        $this->from(route('cpanel.two-factor.show'))
            ->post(route('cpanel.two-factor.store'), ['code' => $this->otp($this->pendingSecret())])
            ->assertSessionHasErrors('code');

        $this->admin->refresh();
        $this->assertSame($confirmed, $this->admin->store_two_factor_secret);
        $this->assertSame($replacement, $this->admin->store_two_factor_pending_secret);
        $this->assertSame($replacementCodes, $this->admin->store_two_factor_pending_recovery_codes);
        Event::assertNotDispatched(TwoFactorAuthenticationEnabled::class);
    }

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
        $this->admin->refresh();
        $this->assertNotNull($this->admin->store_two_factor_pending_secret);
    }

    private function pendingSecret(): string
    {
        $cipher = $this->admin->refresh()->store_two_factor_pending_secret;
        $this->assertIsString($cipher);

        return decrypt($cipher);
    }

    private function otp(string $secret): string
    {
        return (new Google2FA)->getCurrentOtp($secret);
    }
}
