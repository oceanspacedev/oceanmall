<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Fortify\Features;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Livewire\Pages\Auth\Login as PanelLogin;
use Shopper\Livewire\Pages\Customers\Show;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A suspended or anonymized account gets no new way in: no web login, no
 * mobile token, no finished two-step challenge, and a bearer token issued
 * while the account was being revoked does not authenticate. A suspended
 * account is told why; an anonymized one fails like a wrong password.
 */
final class RevokedAccountLoginTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function revocations(): array
    {
        return [
            'suspended' => ['suspend'],
            'anonymized in cpanel' => ['anonymize'],
        ];
    }

    public function test_an_anonymized_account_cannot_sign_in_on_the_website(): void
    {
        $customer = $this->revoke($this->customer(), 'anonymize');

        $this->post('/login', ['email' => $customer->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => __('auth.failed')]);

        $this->assertGuest();
    }

    public function test_a_suspended_account_is_told_so_on_the_website(): void
    {
        $customer = $this->revoke($this->customer(), 'suspend');

        $this->post('/login', ['email' => $customer->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => 'Akun Anda telah dinonaktifkan sementara.']);

        $this->assertGuest();
    }

    public function test_an_anonymized_account_gets_no_mobile_token(): void
    {
        $customer = $this->revoke($this->customer(), 'anonymize');

        $this->postJson('/api/v1/auth/login', ['email' => $customer->email, 'password' => 'password'])
            ->assertStatus(422)
            ->assertExactJson(['message' => 'Email atau kata sandi salah.']);

        $this->assertSame(0, $customer->tokens()->count());
    }

    public function test_a_suspended_account_is_told_so_in_the_app(): void
    {
        $customer = $this->revoke($this->customer(), 'suspend');

        $this->postJson('/api/v1/auth/login', ['email' => $customer->email, 'password' => 'password'])
            ->assertForbidden()
            ->assertExactJson(['message' => 'Akun ini telah dinonaktifkan sementara.']);

        $this->assertSame(0, $customer->tokens()->count());
    }

    /**
     * A login that passed its checks just before the account was revoked
     * hands out its token after the revocation deleted the others.
     */
    #[DataProvider('revocations')]
    public function test_a_token_issued_after_the_revocation_does_not_authenticate(string $revocation): void
    {
        $customer = $this->revoke($this->customer(), $revocation);
        $token = $customer->createToken('mobile')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_a_token_of_an_active_account_still_authenticates(): void
    {
        $customer = $this->customer();
        $token = $customer->createToken('mobile')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $customer->id);
    }

    #[DataProvider('revocations')]
    public function test_a_pending_two_factor_challenge_does_not_finish_after_the_revocation(string $revocation): void
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
        $customer = $this->customer(twoFactor: true);

        $this->post('/login', ['email' => $customer->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));

        $this->revoke($customer, $revocation);
        Event::fake([Login::class]);

        $this->post(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1']);

        $this->assertGuest();
        Event::assertNotDispatched(Login::class);
        $this->assertSame(['recovery-code-1'], $customer->fresh()?->recoveryCodes(), 'the recovery code was spent');
    }

    /**
     * Shopper's panel challenge spent the recovery code, and fired Login,
     * before the panel refused the account suspended since the password step.
     */
    public function test_a_suspended_staff_member_spends_no_recovery_code_on_the_panel_challenge(): void
    {
        config()->set('shopper.auth.2fa_enabled', true);
        $this->configureShopperCpanel();
        $staff = User::factory()->create([
            'store_two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'),
            'store_two_factor_recovery_codes' => encrypt(json_encode(['cpanel-recovery-one'])),
        ]);
        $staff->assignRole(config('shopper.admin.roles.admin'));

        $login = Livewire::test(PanelLogin::class)
            ->set('data.email', $staff->email)
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertHasNoErrors();
        $this->assertNotNull($login->get('challengedUserId'));

        $staff->suspend();
        Event::fake([Login::class]);

        $login->set('useRecoveryCode', true)
            ->set('twoFactorData.recovery_code', 'cpanel-recovery-one')
            ->call('authenticate')
            ->assertHasErrors(['data.email' => __('Your staff account has been suspended.')]);

        $this->assertSame(['cpanel-recovery-one'], $staff->fresh()?->getStoreAuthenticationRecoveryCodes(), 'the recovery code was spent');
        Event::assertNotDispatched(Login::class);
        $this->assertGuest();
    }

    /** Anonymizing does not clear a suspension: the account still belongs to no one. */
    public function test_an_anonymized_account_fails_like_a_wrong_password_even_while_suspended(): void
    {
        $customer = $this->revoke($this->customer(), 'anonymize');
        $customer->suspend();

        $this->post('/login', ['email' => $customer->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => __('auth.failed')]);
        $this->assertGuest();

        $this->postJson('/api/v1/auth/login', ['email' => $customer->email, 'password' => 'password'])
            ->assertStatus(422)
            ->assertExactJson(['message' => 'Email atau kata sandi salah.']);

        Livewire::test(PanelLogin::class)
            ->set('data.email', $customer->email)
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertHasErrors(['data.email' => __('shopper::pages/auth.login.failed')]);
        $this->assertGuest();
    }

    /**
     * The panel answers an account it refuses before Shopper signs it in. That
     * answer comes after the panel's attempt limit, as Shopper's own does, so
     * it never tells a correct password apart once guessing is paused.
     */
    public function test_the_panel_tells_a_refused_account_apart_only_within_its_attempt_limit(): void
    {
        $customer = $this->revoke($this->customer(), 'suspend');
        $login = Livewire::test(PanelLogin::class)->set('data.email', $customer->email);

        foreach (range(1, 5) as $attempt) {
            $login->set('data.password', 'wrong-'.$attempt)
                ->call('authenticate')
                ->assertHasErrors(['data.email' => __('shopper::pages/auth.login.failed')]);
        }

        $login->set('data.password', 'password')->call('authenticate');

        $this->assertStringStartsWith(
            Str::before(__('shopper::pages/auth.login.throttled'), ':seconds'),
            (string) $login->errors()->first('data.email'),
        );
        $this->assertGuest();
    }

    /** Shopper's form lets a number through and its hash check coerces it: the panel fails it closed. */
    public function test_a_numeric_password_of_a_refused_account_signs_nothing_in(): void
    {
        $customer = $this->revoke($this->customer(), 'suspend');
        $customer->forceFill(['password' => '12345678'])->saveQuietly();
        Event::fake([Login::class]);

        Livewire::test(PanelLogin::class)
            ->set('data.email', $customer->email)
            ->set('data.password', 12345678)
            ->call('authenticate')
            ->assertHasErrors(['data.email' => __('shopper::pages/auth.login.failed')]);

        Event::assertNotDispatched(Login::class);
        $this->assertGuest();
    }

    /** A refused account is answered once, right or wrong, so its two answers cost the same. */
    #[DataProvider('revocations')]
    public function test_the_panel_checks_a_refused_accounts_password_once_either_way(string $revocation): void
    {
        $customer = $this->revoke($this->customer(), $revocation);
        $lookups = 0;
        DB::listen(static function ($query) use (&$lookups): void {
            if (str_contains($query->sql, 'from "users"') && str_contains($query->sql, '"email"')) {
                $lookups++;
            }
        });

        foreach (['password', 'wrong-password'] as $password) {
            $lookups = 0;
            Livewire::test(PanelLogin::class)
                ->set('data.email', $customer->email)
                ->set('data.password', $password)
                ->call('authenticate')
                ->assertHasErrors('data.email');
            $this->assertSame(1, $lookups, $password.': Shopper looked the refused account up again');
        }
        $this->assertGuest();
    }

    /** A refused account's generic failure leaves the form as an unknown email's does. */
    public function test_a_refused_accounts_generic_failure_leaves_the_same_form_state_as_an_unknown_email(): void
    {
        $anonymized = $this->revoke($this->customer(), 'anonymize');
        $suspended = $this->revoke($this->customer(), 'suspend');
        $state = static fn (string $email, string $password): array => Livewire::test(PanelLogin::class)
            ->set('data.email', $email)
            ->set('data.password', $password)
            ->call('authenticate')
            ->assertHasErrors(['data.email' => __('shopper::pages/auth.login.failed')])
            ->instance()->all();
        $form = static fn (array $all): array => Arr::except($all, ['data.email', 'data.password']);
        $unknown = $form($state('nobody@example.com', 'password'));

        $this->assertEquals($unknown, $form($state($anonymized->email, 'password')));
        $this->assertEquals($unknown, $form($state($anonymized->email, 'wrong-password')));
        $this->assertEquals($unknown, $form($state($suspended->email, 'wrong-password')));
    }

    private function customer(bool $twoFactor = false): User
    {
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.user'), 'guard_name' => 'web']);
        $factory = User::factory();
        $customer = ($twoFactor ? $factory->withTwoFactor() : $factory)->create();
        $customer->assignRole(config('shopper.admin.roles.user'));

        return $customer;
    }

    private function revoke(User $customer, string $revocation): User
    {
        if ($revocation === 'suspend') {
            $customer->suspend();

            return $customer;
        }

        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));
        Livewire::actingAs($admin)
            ->test(Show::class, ['user' => $customer->id])
            ->callAction('anonymize');
        auth()->forgetGuards();

        $customer->refresh();
        $this->assertStringEndsWith('@anonymized.local', (string) $customer->email);

        return $customer;
    }
}
