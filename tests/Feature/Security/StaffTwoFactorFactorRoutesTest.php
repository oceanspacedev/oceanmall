<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Fortify's two-factor routes ask only for the password. A staff member who
 * holds a second factor must pass it in this session before creating,
 * replacing, confirming or reading one, or a password-only session could
 * enrol a factor of its own and walk into /cpanel with it (review l2l3-r2,
 * probes A and A2).
 */
final class StaffTwoFactorFactorRoutesTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private function admin(array $attributes = []): User
    {
        $this->configureShopperCpanel();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin = User::factory()->create($attributes);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }

    private function adminWithStorefrontSecret(): User
    {
        return $this->admin([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt(self::SECRET),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['sf-recovery-one'])),
            'two_factor_confirmed_at' => now(),
        ]);
    }

    private function otp(string $secret = self::SECRET): string
    {
        return (new Google2FA)->getCurrentOtp($secret);
    }

    private function confirmPassword(): void
    {
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    public function test_a_store_secret_holder_cannot_enrol_a_storefront_factor_before_passing(): void
    {
        config()->set('shopper.auth.2fa_enabled', true);
        $admin = $this->admin([
            'store_two_factor_secret' => encrypt(self::SECRET),
            'store_two_factor_recovery_codes' => encrypt(json_encode(['cpanel-recovery-one'])),
        ]);

        // The storefront /login asks nothing more: the account has no Fortify factor.
        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($admin);
        $this->confirmPassword();

        $this->post(route('two-factor.enable'))->assertForbidden();
        $this->assertNull($admin->refresh()->two_factor_secret);
        $this->post(route('two-factor.confirm'), ['code' => $this->otp()])->assertForbidden();

        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));
        $this->assertAuthenticatedAs($admin);
    }

    public function test_a_storefront_factor_holder_cannot_replace_or_read_it_before_passing(): void
    {
        $admin = $this->adminWithStorefrontSecret();
        $this->actingAs($admin);
        $this->confirmPassword();

        $this->post(route('two-factor.enable'), ['force' => true])->assertForbidden();
        $this->assertSame(self::SECRET, Fortify::currentEncrypter()->decrypt($admin->refresh()->two_factor_secret));
        $this->post(route('two-factor.confirm'), ['code' => $this->otp()])->assertForbidden();
        $this->getJson(route('two-factor.qr-code'))->assertForbidden();
        $this->getJson(route('two-factor.secret-key'))->assertForbidden();
        $this->getJson(route('two-factor.recovery-codes'))->assertForbidden();
        $this->postJson(route('two-factor.regenerate-recovery-codes'))->assertForbidden();
        $this->deleteJson(route('two-factor.disable'))->assertForbidden();
        $this->assertNotNull($admin->refresh()->two_factor_confirmed_at);

        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));

        // Once the existing factor is passed, the account manages its factor as before.
        $this->post(route('cpanel.two-factor.store'), ['code' => $this->otp()])->assertRedirect(route('shopper.dashboard'));
        $this->getJson(route('two-factor.recovery-codes'))->assertOk()->assertExactJson(['sf-recovery-one']);
        $this->getJson(route('two-factor.secret-key'))->assertOk()->assertJson(['secretKey' => self::SECRET]);
    }

    public function test_a_factor_set_up_on_the_storefront_is_asked_for_once_at_the_cpanel(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $this->confirmPassword();

        $this->post(route('two-factor.enable'))->assertRedirect();
        $secret = Fortify::currentEncrypter()->decrypt($admin->refresh()->two_factor_secret);
        $this->post(route('two-factor.confirm'), ['code' => $this->otp($secret)])->assertRedirect();
        $this->assertNotNull($admin->refresh()->two_factor_confirmed_at);

        // Confirming a factor is not a sign-in challenge: /cpanel asks for a code.
        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));

        // The code used to confirm cannot be replayed; a recovery code of the new factor passes.
        $this->post(route('cpanel.two-factor.store'), ['code' => $admin->refresh()->recoveryCodes()[0]])
            ->assertRedirect(route('shopper.dashboard'));
        $this->get(route('shopper.dashboard'))->assertOk();
    }

    /** A storefront factor set up in an earlier session and never confirmed. */
    private function pendingStorefrontSecret(): array
    {
        return [
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt(self::SECRET),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['pending-recovery-one'])),
            'two_factor_confirmed_at' => null,
        ];
    }

    /**
     * Fortify marks the start of a setup on the first visit to the security
     * page and drops the unconfirmed secret on a visit in a later second.
     */
    private function openedTheSecurityPageAMinuteAgo(): void
    {
        $this->withSession(['two_factor_empty_at' => time() - 60, 'two_factor_confirming_at' => time() - 60]);
    }

    public function test_the_security_page_keeps_a_pending_setup_until_the_factor_is_passed(): void
    {
        $admin = $this->admin([
            'store_two_factor_secret' => encrypt(self::SECRET),
            'store_two_factor_recovery_codes' => encrypt(json_encode(['cpanel-recovery-one'])),
            ...$this->pendingStorefrontSecret(),
        ]);

        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect();
        $this->confirmPassword();
        $this->openedTheSecurityPageAMinuteAgo();

        $response = $this->get(route('security.edit'));

        $this->assertNotNull($admin->refresh()->two_factor_secret);
        $response->assertRedirect(route('cpanel.two-factor.show'));
        $this->withHeader('X-Inertia', 'true')->get(route('security.edit'))
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', route('cpanel.two-factor.show'));
        $this->flushHeaders();

        $this->post(route('cpanel.two-factor.store'), ['code' => $this->otp()])
            ->assertRedirect(route('security.edit'));
        $this->get(route('security.edit'))->assertOk();
    }

    public function test_customers_keep_fortifys_cleanup_of_an_unfinished_setup(): void
    {
        $customer = User::factory()->create($this->pendingStorefrontSecret());
        $this->actingAs($customer);
        $this->confirmPassword();
        $this->openedTheSecurityPageAMinuteAgo();

        $this->get(route('security.edit'))->assertOk();

        $this->assertNull($customer->refresh()->two_factor_secret);
    }

    public function test_customers_manage_their_own_factor_as_before(): void
    {
        $customer = User::factory()->create([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt(self::SECRET),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['customer-recovery-one'])),
            'two_factor_confirmed_at' => now(),
        ]);
        $this->actingAs($customer);
        $this->confirmPassword();

        $this->getJson(route('two-factor.recovery-codes'))->assertOk()->assertExactJson(['customer-recovery-one']);
        $this->post(route('two-factor.enable'), ['force' => true])->assertRedirect();
        $this->assertNotSame(self::SECRET, Fortify::currentEncrypter()->decrypt($customer->refresh()->two_factor_secret));
    }
}
