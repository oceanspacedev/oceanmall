<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Livewire\Pages\Customers\Show;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Anonymizing or suspending an account in /cpanel signs out the browser
 * sessions it already holds, whichever driver stores them (production runs
 * Redis). Every request here starts like a new PHP process: the guards and
 * the session store are rebuilt, only the cookies travel, so the session is
 * read back from the configured driver.
 */
final class RevokedAccountSessionTest extends TestCase
{
    use RefreshDatabase;

    private ?string $sessionFiles = null;

    /** @return array<string, array{string}> */
    public static function sessionDrivers(): array
    {
        return [
            'database' => ['database'],
            'file' => ['file'],
        ];
    }

    protected function tearDown(): void
    {
        if ($this->sessionFiles !== null) {
            File::deleteDirectory($this->sessionFiles);
        }

        parent::tearDown();
    }

    #[DataProvider('sessionDrivers')]
    public function test_anonymizing_a_customer_in_cpanel_signs_out_their_open_web_session(string $driver): void
    {
        $this->useSessionDriver($driver);
        $customer = $this->customer();
        $cookies = $this->signIn($customer);
        $this->browse($cookies, '/account/orders')->assertOk();

        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));
        Livewire::actingAs($admin)
            ->test(Show::class, ['user' => $customer->id])
            ->callAction('anonymize');
        $this->assertStringEndsWith('@anonymized.local', (string) $customer->fresh()?->email);

        $this->browse($cookies, '/account/orders')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    #[DataProvider('sessionDrivers')]
    public function test_suspending_an_account_signs_out_its_open_web_session(string $driver): void
    {
        $this->useSessionDriver($driver);
        $customer = $this->customer();
        $cookies = $this->signIn($customer);
        $this->browse($cookies, '/account/orders')->assertOk();

        $customer->fresh()?->suspend();

        $this->browse($cookies, '/account/orders')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    #[DataProvider('sessionDrivers')]
    public function test_a_remember_me_cookie_signs_in_until_the_account_is_suspended(string $driver): void
    {
        $this->useSessionDriver($driver);
        $customer = $this->customer();
        $recaller = Auth::guard('web')->getRecallerName();
        $cookies = $this->signIn($customer, remember: true);
        $this->assertArrayHasKey($recaller, $cookies);

        // Only the remember-me cookie: a browser whose session expired.
        $rememberOnly = [$recaller => $cookies[$recaller]];
        $this->browse($rememberOnly, '/account/orders')->assertOk();

        $customer->fresh()?->suspend();

        $this->browse($rememberOnly, '/account/orders')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    private function useSessionDriver(string $driver): void
    {
        if ($driver === 'file') {
            $this->sessionFiles = storage_path('framework/testing/sessions-'.bin2hex(random_bytes(6)));
            File::ensureDirectoryExists($this->sessionFiles);
            config()->set('session.files', $this->sessionFiles);
        }

        config()->set('session.driver', $driver);
        $this->startNewProcess();
    }

    private function customer(): User
    {
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.user'), 'guard_name' => 'web']);
        $customer = User::factory()->create();
        $customer->assignRole(config('shopper.admin.roles.user'));

        return $customer;
    }

    /**
     * Signs in through the real login form and returns the cookies the browser keeps.
     *
     * @return array<string, string>
     */
    private function signIn(User $user, bool $remember = false): array
    {
        $response = $this->post('/login', array_filter([
            'email' => $user->email,
            'password' => 'password',
            'remember' => $remember ? 'on' : null,
        ]));
        $response->assertRedirect();

        $cookies = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = (string) $response->getCookie($cookie->getName())?->getValue();
        }

        $this->assertArrayHasKey((string) config('session.cookie'), $cookies);

        return $cookies;
    }

    /** @param  array<string, string>  $cookies */
    private function browse(array $cookies, string $uri): TestResponse
    {
        $this->startNewProcess();
        $this->defaultCookies = [];

        return $this->withCookies($cookies)->get($uri);
    }

    private function startNewProcess(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
    }
}
