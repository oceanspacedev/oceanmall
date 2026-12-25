<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Support\DemoAccounts;
use Database\Seeders\StoreConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Database\Seeders\AuthTableSeeder;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The demo administrator and the test customer have a password written in
 * the repository: it is a public one wherever the login page is reachable.
 */
final class DemoAccountPasswordsTest extends TestCase
{
    use RefreshDatabase;

    private const string SHARED_HOST = 'https://staging-mall.example.com';

    #[DataProvider('hosts')]
    public function test_only_a_local_development_host_may_hold_the_documented_password(string $url, bool $local): void
    {
        config()->set('app.url', $url);

        $this->assertSame($local, DemoAccounts::isLocalHost($url));
        $this->assertSame($local, DemoAccounts::allowedHere());

        $this->app->detectEnvironment(static fn (): string => 'production');
        $this->assertFalse(DemoAccounts::allowedHere());
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function hosts(): array
    {
        return [
            'localhost with a port' => ['http://localhost:8000', true],
            'loopback v4' => ['http://127.0.0.1:8010', true],
            'loopback v6' => ['http://[::1]:8000', true],
            'a .test name' => ['https://oceanmall.test', true],
            'a .localhost name' => ['http://shop.localhost', true],
            'the staging domain' => ['https://staging-mall.oceanspace.co.id', false],
            'a public address' => ['http://30.30.30.230:8089', false],
            'a LAN address' => ['http://192.168.1.20:8000', false],
            'a .local name' => ['http://m4mini.local:8000', false],
            'a name that only starts like loopback' => ['http://127.0.0.1.example.com', false],
            'a name that only contains test' => ['https://test.example.com', false],
            'no host' => ['', false],
        ];
    }

    public function test_a_script_gets_the_test_customer_on_a_local_host_only(): void
    {
        $this->assertSame(
            [DemoAccounts::CUSTOMER, DemoAccounts::PASSWORD],
            DemoAccounts::customerLogin('http://127.0.0.1:8000', '', ''),
        );
        $this->assertNull(DemoAccounts::customerLogin(self::SHARED_HOST, '', ''));
        $this->assertNull(DemoAccounts::customerLogin(self::SHARED_HOST, 'tester@example.com', ''));
        $this->assertSame(
            ['tester@example.com', 'a-password-of-its-own'],
            DemoAccounts::customerLogin(self::SHARED_HOST, 'tester@example.com', 'a-password-of-its-own'),
        );
    }

    public function test_the_report_fails_on_a_shared_host_and_changes_nothing(): void
    {
        config()->set('app.url', self::SHARED_HOST);
        $admin = $this->demoAccount(DemoAccounts::ADMIN);
        $customer = $this->demoAccount(DemoAccounts::CUSTOMER, 'changed-by-its-owner');

        $this->assertSame(1, Artisan::call('accounts:demo-passwords'));
        $output = Artisan::output();

        $this->assertStringContainsString('shared host', $output);
        $this->assertMatchesRegularExpression('/'.preg_quote(DemoAccounts::ADMIN, '/').'.*DOCUMENTED/', $output);
        $this->assertMatchesRegularExpression('/'.preg_quote(DemoAccounts::CUSTOMER, '/').'.*changed/', $output);
        $this->assertStringContainsString('--rotate', $output);

        $this->assertTrue(Hash::check(DemoAccounts::PASSWORD, $admin->fresh()->password));
        $this->assertTrue(Hash::check('changed-by-its-owner', $customer->fresh()->password));
    }

    public function test_a_staff_account_that_kept_the_documented_password_under_another_address_is_found(): void
    {
        config()->set('app.url', self::SHARED_HOST);

        // The demo administrator renamed to its user's own address, a
        // colleague with a password of their own, and a shopper who happens
        // to use the same word: only staff are read.
        $renamed = $this->staff('owner@example.com', DemoAccounts::PASSWORD);
        $colleague = $this->staff('colleague@example.com', 'a-password-of-their-own');
        $shopper = User::factory()->create(['email' => 'shopper@example.com', 'password' => DemoAccounts::PASSWORD]);
        $shopper->assignRole($this->role((string) config('shopper.admin.roles.user')));

        $this->assertSame([$renamed->id], DemoAccounts::exposed()->pluck('id')->all());

        $this->assertSame(1, Artisan::call('accounts:demo-passwords'));
        $output = Artisan::output();
        $this->assertMatchesRegularExpression('/owner@example\.com.*DOCUMENTED/', $output);
        $this->assertStringNotContainsString('colleague@example.com', $output);
        $this->assertStringNotContainsString('shopper@example.com', $output);

        $this->assertSame(0, Artisan::call('accounts:demo-passwords', ['--rotate' => true]));
        $this->assertSame(1, preg_match('/owner@example\.com\s+new password: (\S+)/', Artisan::output(), $match));

        $this->assertTrue(Hash::check($match[1], $renamed->fresh()->password));
        $this->assertTrue(Hash::check('a-password-of-their-own', $colleague->fresh()->password));
        $this->assertTrue(Hash::check(DemoAccounts::PASSWORD, $shopper->fresh()->password));
    }

    public function test_the_report_passes_where_the_documented_password_is_expected_or_gone(): void
    {
        // No demo account at all.
        config()->set('app.url', self::SHARED_HOST);
        $this->artisan('accounts:demo-passwords')->assertSuccessful();

        // A local development host: the documented password is how it is used.
        config()->set('app.url', 'http://localhost:8000');
        $admin = $this->demoAccount(DemoAccounts::ADMIN);
        $this->artisan('accounts:demo-passwords')
            ->assertSuccessful()
            ->expectsOutputToContain('local development host');
        $this->assertTrue(Hash::check(DemoAccounts::PASSWORD, $admin->fresh()->password));

        // A shared host whose accounts were all changed.
        config()->set('app.url', self::SHARED_HOST);
        $admin->forceFill(['password' => 'changed-by-its-owner'])->save();
        $this->artisan('accounts:demo-passwords')
            ->assertSuccessful()
            ->expectsOutputToContain('No account has the documented password');
    }

    public function test_rotate_replaces_only_the_documented_password_and_ends_app_tokens(): void
    {
        config()->set('app.url', self::SHARED_HOST);
        $admin = $this->demoAccount(DemoAccounts::ADMIN);
        $customer = $this->demoAccount(DemoAccounts::CUSTOMER, 'changed-by-its-owner');
        $stranger = User::factory()->create(['password' => DemoAccounts::PASSWORD]);

        // Whoever knew the public password could have enrolled a second
        // factor of their own, on the storefront or in the panel.
        $admin->forceFill([
            'remember_token' => 'remember-me-of-the-old-password',
            'two_factor_secret' => encrypt('a-storefront-secret'),
            'two_factor_recovery_codes' => encrypt('[]'),
            'two_factor_confirmed_at' => now(),
            'store_two_factor_secret' => encrypt('a-panel-secret'),
            'store_two_factor_recovery_codes' => encrypt('[]'),
        ])->save();
        $customer->forceFill(['two_factor_secret' => encrypt('its-own-secret'), 'two_factor_confirmed_at' => now()])->save();
        $admin->createToken('app');
        $customer->createToken('app');

        $this->assertSame(0, Artisan::call('accounts:demo-passwords', ['--rotate' => true]));
        $output = Artisan::output();

        $this->assertSame(1, preg_match('/'.preg_quote(DemoAccounts::ADMIN, '/').'\s+new password: (\S+)/', $output, $match));
        $this->assertStringNotContainsString(DemoAccounts::CUSTOMER.'  new password', $output);

        $admin->refresh();
        $this->assertGreaterThanOrEqual(24, mb_strlen($match[1]));
        $this->assertTrue(Hash::check($match[1], $admin->password));
        $this->assertFalse(Hash::check(DemoAccounts::PASSWORD, $admin->password));
        $this->assertNotSame('remember-me-of-the-old-password', $admin->remember_token);
        $this->assertSame(0, $admin->tokens()->count());
        $this->assertFalse(DemoAccounts::hasSecondFactor($admin));
        $this->assertNull($admin->two_factor_confirmed_at);
        $this->assertNull($admin->two_factor_recovery_codes);
        $this->assertNull($admin->store_two_factor_recovery_codes);
        $this->assertStringContainsString('two-step login removed', $output);

        // Accounts it has no business with: one already changed, and any
        // other account (it reads the two demo accounts only).
        $this->assertTrue(Hash::check('changed-by-its-owner', $customer->fresh()->password));
        $this->assertSame(1, $customer->tokens()->count());
        $this->assertTrue(DemoAccounts::hasSecondFactor($customer->fresh()));
        $this->assertTrue(Hash::check(DemoAccounts::PASSWORD, $stranger->fresh()->password));

        // Nothing left to rotate: a second run prints no password.
        $this->assertSame(0, Artisan::call('accounts:demo-passwords', ['--rotate' => true]));
        $this->assertStringNotContainsString('new password', Artisan::output());
        $this->assertTrue(Hash::check($match[1], $admin->fresh()->password));
    }

    public function test_a_demo_account_someone_else_changed_is_taken_back_only_when_asked(): void
    {
        config()->set('app.url', self::SHARED_HOST);
        $admin = $this->demoAccount(DemoAccounts::ADMIN, 'set-by-whoever-signed-in-first');
        $colleague = $this->staff('colleague@example.com', 'a-password-of-their-own');

        // Reported as changed, and left alone by a plain rotate.
        $this->artisan('accounts:demo-passwords')
            ->assertSuccessful()
            ->expectsOutputToContain('--rotate --also-changed');
        $this->assertSame(0, Artisan::call('accounts:demo-passwords', ['--rotate' => true]));
        $this->assertStringNotContainsString('new password', Artisan::output());
        $this->assertTrue(Hash::check('set-by-whoever-signed-in-first', $admin->fresh()->password));

        $this->assertSame(0, Artisan::call('accounts:demo-passwords', ['--rotate' => true, '--also-changed' => true]));
        $this->assertSame(1, preg_match('/'.preg_quote(DemoAccounts::ADMIN, '/').'\s+new password: (\S+)/', Artisan::output(), $match));

        $this->assertTrue(Hash::check($match[1], $admin->fresh()->password));
        // Only the demo addresses: a staff account with its own password stays.
        $this->assertTrue(Hash::check('a-password-of-their-own', $colleague->fresh()->password));
    }

    public function test_a_web_session_opened_with_the_documented_password_ends_once_it_is_rotated(): void
    {
        config()->set('app.url', self::SHARED_HOST);
        $customer = $this->demoAccount(DemoAccounts::CUSTOMER);

        $this->post(route('login.store'), ['email' => $customer->email, 'password' => DemoAccounts::PASSWORD]);
        $this->assertAuthenticatedAs($customer);

        // The next request of that browser, as a new PHP request reads it.
        Auth::forgetGuards();
        $this->get(route('dashboard'))->assertOk();

        $this->artisan('accounts:demo-passwords', ['--rotate' => true])->assertSuccessful();

        Auth::forgetGuards();
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();

        // And the documented password no longer signs in.
        $this->post(route('login.store'), ['email' => $customer->email, 'password' => DemoAccounts::PASSWORD]);
        $this->assertGuest();
    }

    public function test_a_panel_session_of_the_seeded_administrator_ends_once_it_is_rotated(): void
    {
        // The administrator as a developer's machine seeds it.
        config()->set('app.url', 'http://localhost:8000');
        $this->artisan('db:seed', ['--class' => AuthTableSeeder::class])->assertSuccessful();
        $this->artisan('db:seed', ['--class' => StoreConfigSeeder::class])->assertSuccessful();
        $admin = User::query()->where('email', DemoAccounts::ADMIN)->sole();
        $this->assertTrue(DemoAccounts::hasDocumentedPassword($admin));

        config()->set('app.url', self::SHARED_HOST);

        Auth::guard('web')->login($admin);
        Auth::forgetGuards();
        $this->get('/cpanel/dashboard')->assertOk();

        $this->artisan('accounts:demo-passwords', ['--rotate' => true])->assertSuccessful();

        Auth::forgetGuards();
        $this->get('/cpanel/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    private function demoAccount(string $email, string $password = DemoAccounts::PASSWORD): User
    {
        return User::factory()->create(['email' => $email, 'password' => $password]);
    }

    private function staff(string $email, string $password): User
    {
        $user = User::factory()->create(['email' => $email, 'password' => $password]);
        $user->assignRole($this->role((string) config('shopper.admin.roles.admin')));

        return $user;
    }

    private function role(string $name): Role
    {
        return Role::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }
}
