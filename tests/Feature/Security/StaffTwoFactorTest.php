<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use App\Support\StaffTwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Fortify;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Order;
use Shopper\Livewire\Pages\Auth\Login;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A staff member who holds a second factor (the /cpanel store secret or the
 * storefront Fortify secret) reaches /cpanel only after passing it in this
 * session, whichever login page signed them in (D-L5-1).
 */
final class StaffTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private bool $configured = false;

    private function admin(array $attributes = []): User
    {
        if (! $this->configured) {
            $this->configureShopperCpanel();
            $this->configured = true;
        }

        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin = User::factory()->create($attributes);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }

    private function adminWithCpanelSecret(): User
    {
        return $this->admin([
            'store_two_factor_secret' => encrypt(self::SECRET),
            'store_two_factor_recovery_codes' => encrypt(json_encode(['cpanel-recovery-one'])),
        ]);
    }

    private function adminWithStorefrontSecret(): User
    {
        return $this->admin([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt(self::SECRET),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['storefront-recovery-one'])),
            'two_factor_confirmed_at' => now(),
        ]);
    }

    private function code(): string
    {
        return (new Google2FA)->getCurrentOtp(self::SECRET);
    }

    private function order(): Order
    {
        return Order::factory()->create([
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
        ]);
    }

    public function test_a_password_only_storefront_login_does_not_open_cpanel_for_staff_with_a_cpanel_secret(): void
    {
        $admin = $this->adminWithCpanelSecret();
        $order = $this->order();

        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($admin);

        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));
        $this->get(route('shopper.orders.index'))->assertRedirect(route('cpanel.two-factor.show'));
        $this->get(route('cpanel.orders.invoice', $order))->assertRedirect(route('cpanel.two-factor.show'));
        // A refused /cpanel request is rendered by Shopper as its forbidden page.
        $this->getJson(route('cpanel.orders.invoice', $order))->assertRedirect(route('shopper.forbidden'));
    }

    public function test_a_password_only_cpanel_login_does_not_open_cpanel_for_staff_with_a_storefront_secret(): void
    {
        config()->set('shopper.auth.2fa_enabled', false);
        $admin = $this->adminWithStorefrontSecret();

        Livewire::test(Login::class)
            ->set('data.email', $admin->email)
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertHasNoErrors();
        $this->assertAuthenticatedAs($admin);

        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));
    }

    public function test_the_challenge_takes_the_cpanel_code_and_returns_to_the_page_asked_for(): void
    {
        $admin = $this->adminWithCpanelSecret();
        $this->actingAs($admin);

        $this->get(route('shopper.orders.index'))->assertRedirect(route('cpanel.two-factor.show'));
        $this->get(route('cpanel.two-factor.show'))->assertOk()->assertSee('Verifikasi dua langkah');

        $this->from(route('cpanel.two-factor.show'))
            ->post(route('cpanel.two-factor.store'), ['code' => '000000'])
            ->assertRedirect(route('cpanel.two-factor.show'))
            ->assertSessionHasErrors('code');
        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));

        // Back to the last /cpanel page asked for before the code.
        $this->post(route('cpanel.two-factor.store'), ['code' => $this->code()])
            ->assertRedirect(route('shopper.dashboard'));
        $this->get(route('shopper.orders.index'))->assertOk();
        $this->get(route('cpanel.two-factor.show'))->assertRedirect(route('shopper.dashboard'));
    }

    public function test_the_challenge_takes_the_storefront_code_or_a_recovery_code_once(): void
    {
        $admin = $this->adminWithStorefrontSecret();
        $this->actingAs($admin);

        $this->post(route('cpanel.two-factor.store'), ['code' => $this->code()])->assertRedirect();
        $this->get(route('shopper.dashboard'))->assertOk();

        $other = $this->adminWithCpanelSecret();
        $this->flushSession();
        $this->actingAs($other);

        $this->post(route('cpanel.two-factor.store'), ['code' => 'cpanel-recovery-one'])->assertRedirect();
        $this->get(route('shopper.dashboard'))->assertOk();
        $this->assertNotContains('cpanel-recovery-one', $other->fresh()->getStoreAuthenticationRecoveryCodes());
    }

    public function test_wrong_codes_pause_the_challenge(): void
    {
        $admin = $this->adminWithCpanelSecret();
        $this->actingAs($admin);

        foreach (range(1, 5) as $_) {
            $this->post(route('cpanel.two-factor.store'), ['code' => '000000'])->assertSessionHasErrors('code');
        }

        $this->post(route('cpanel.two-factor.store'), ['code' => $this->code()])
            ->assertSessionHasErrors(['code' => 'Terlalu banyak percobaan kode. Coba lagi dalam 10 menit.']);
        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));
    }

    public function test_passing_the_storefront_challenge_opens_cpanel_without_a_second_prompt(): void
    {
        $admin = $this->adminWithStorefrontSecret();

        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));
        $this->post(route('two-factor.login.store'), ['code' => $this->code()])->assertRedirect();
        $this->assertAuthenticatedAs($admin);

        $this->get(route('shopper.dashboard'))->assertOk();
    }

    /** Production turns on Shopper's own code step and the required staff factor. */
    private function productionSwitches(): void
    {
        config()->set('shopper.auth.2fa_enabled', true);
        config()->set('shopper.auth.require_two_factor', true);
    }

    public function test_with_the_production_switches_a_storefront_login_is_asked_for_the_cpanel_code(): void
    {
        $this->productionSwitches();
        $admin = $this->adminWithCpanelSecret();

        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect();

        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));
        $this->assertAuthenticatedAs($admin);
        $this->get(route('cpanel.two-factor.show'))->assertOk()->assertSee('Verifikasi dua langkah');

        $this->post(route('cpanel.two-factor.store'), ['code' => $this->code()])
            ->assertRedirect(route('shopper.dashboard'));
        $this->get(route('shopper.dashboard'))->assertOk();
    }

    public function test_with_the_production_switches_the_storefront_challenge_opens_cpanel_for_a_holder_of_both_secrets(): void
    {
        $this->productionSwitches();
        $admin = $this->admin([
            'store_two_factor_secret' => encrypt(self::SECRET),
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt(self::SECRET),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['storefront-recovery-one'])),
            'two_factor_confirmed_at' => now(),
        ]);

        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));
        $this->post(route('two-factor.login.store'), ['code' => $this->code()])->assertRedirect();

        $this->get(route('shopper.dashboard'))->assertOk();
        $this->assertAuthenticatedAs($admin);
    }

    public function test_with_the_production_switches_the_cpanel_login_asks_its_code_once(): void
    {
        $this->productionSwitches();
        $admin = $this->adminWithCpanelSecret();

        Livewire::test(Login::class)
            ->set('data.email', $admin->email)
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertHasNoErrors()
            ->set('twoFactorData.code', $this->code())
            ->call('authenticate')
            ->assertHasNoErrors();
        $this->assertAuthenticatedAs($admin);

        $this->get(route('shopper.dashboard'))->assertOk();
    }

    public function test_a_session_marked_for_another_account_does_not_count(): void
    {
        $admin = $this->adminWithCpanelSecret();

        $this->withSession([StaffTwoFactor::SESSION_KEY => (string) ($admin->id + 1)])
            ->actingAs($admin)
            ->get(route('shopper.dashboard'))
            ->assertRedirect(route('cpanel.two-factor.show'));
    }

    public function test_staff_without_a_second_factor_are_unchanged_while_it_is_not_required(): void
    {
        config()->set('shopper.auth.require_two_factor', false);

        $this->actingAs($this->admin())
            ->get(route('shopper.dashboard'))
            ->assertOk();
    }
}
