<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use App\Providers\FortifyServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Many visitors can reach the store from one address. A guest is counted by
 * its browser session or its phone (X-Cart-Token), by the address only when
 * it sends neither, and every guest behind an address shares a higher
 * ceiling, since a session or a token costs nothing to replace.
 */
final class RateLimitPerClientTest extends TestCase
{
    use RefreshDatabase;

    private ?string $panelSnapshot = null;

    private ?TestResponse $panelResponse = null;

    protected function setUp(): void
    {
        parent::setUp();

        // A browser's session is one the store held when its request began.
        config(['session.driver' => 'database']);
        $this->newProcess();
    }

    public function test_two_browsers_behind_one_address_have_their_own_web_budget(): void
    {
        $first = $this->browser();
        $second = $this->browser();

        for ($i = 0; $i < 60; $i++) {
            $this->inBrowser($first)->get('/search?q=kopi')->assertOk();
        }

        $this->inBrowser($first)->get('/search?q=kopi')->assertTooManyRequests();
        $this->inBrowser($second)->get('/search?q=kopi')->assertOk();
    }

    #[DataProvider('phoneRoutes')]
    public function test_two_phones_behind_one_address_have_their_own_budget(string $route, int $perClient): void
    {
        $first = (string) Str::uuid();

        for ($i = 0; $i < $perClient; $i++) {
            $this->assertNotSame(429, $this->fromPhone($route, $first, $i)->getStatusCode());
        }

        $this->fromPhone($route, $first, $perClient)->assertTooManyRequests();
        // The token as the app may send it: the same phone, whatever the case.
        $this->fromPhone($route, Str::upper($first), $perClient)->assertTooManyRequests();
        $this->assertNotSame(429, $this->fromPhone($route, (string) Str::uuid(), 0)->getStatusCode());
    }

    /** @return iterable<string, array{string, int}> */
    public static function phoneRoutes(): iterable
    {
        yield 'login' => ['login', 10];
        yield 'register' => ['register', 10];
        yield 'search' => ['search', 60];
    }

    public function test_a_client_without_session_or_token_is_counted_by_its_address(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/auth/register')->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/register')->assertTooManyRequests();
        $this->fromAddress('10.0.0.2')->postJson('/api/v1/auth/register')->assertUnprocessable();
        // A phone behind the paused address is a client of its own.
        $this->fromAddress('127.0.0.1')->postJson('/api/v1/auth/register', [], ['X-Cart-Token' => (string) Str::uuid()])->assertUnprocessable();
    }

    public function test_a_new_token_on_every_request_still_stops_at_the_address_ceiling(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->postJson('/api/v1/auth/register', [], ['X-Cart-Token' => (string) Str::uuid()])->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/register', [], ['X-Cart-Token' => (string) Str::uuid()])->assertTooManyRequests();
        $this->fromAddress('10.0.0.2')->postJson('/api/v1/auth/register', [], ['X-Cart-Token' => (string) Str::uuid()])->assertUnprocessable();
    }

    public function test_a_paused_client_takes_nothing_more_from_the_ceiling(): void
    {
        $paused = ['X-Cart-Token' => (string) Str::uuid()];

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/auth/register', [], $paused)->assertUnprocessable();
        }

        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/v1/auth/register', [], $paused)->assertTooManyRequests();
        }

        // The ceiling (60) counted the ten requests that passed, nothing else.
        for ($i = 0; $i < 50; $i++) {
            $this->postJson('/api/v1/auth/register', [], ['X-Cart-Token' => (string) Str::uuid()])->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/register', [], ['X-Cart-Token' => (string) Str::uuid()])->assertTooManyRequests();
    }

    public function test_a_token_cannot_spend_a_signed_in_users_budget(): void
    {
        $user = User::factory()->create();
        $token = (string) Str::uuid();
        $asUser = ['X-Cart-Token' => $token, 'Authorization' => 'Bearer '.$user->createToken('app')->plainTextToken];

        for ($i = 0; $i < 60; $i++) {
            $this->postJson('/api/v1/cart/items', [], ['X-Cart-Token' => $token])->assertUnprocessable();
        }

        $this->postJson('/api/v1/cart/items', [], ['X-Cart-Token' => $token])->assertTooManyRequests();
        // The guests behind the address have used up their ceiling as well.
        RateLimiter::increment(md5('mobile-cart'.'guests:127.0.0.1'), amount: 1200);
        $this->postJson('/api/v1/cart/items', [], ['X-Cart-Token' => (string) Str::uuid()])->assertTooManyRequests();

        // The app sends the same token once its user signed in.
        $this->postJson('/api/v1/cart/items', [], $asUser)->assertUnprocessable();
    }

    public function test_guesses_at_one_account_from_many_phones_stop_at_its_budget(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'wrong-password'], ['X-Cart-Token' => (string) Str::uuid()])
                ->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/login', ['email' => strtoupper($user->email), 'password' => 'password'], ['X-Cart-Token' => (string) Str::uuid()])
            ->assertTooManyRequests();
        $this->postJson('/api/v1/auth/login', ['email' => $other->email, 'password' => 'password'], ['X-Cart-Token' => (string) Str::uuid()])
            ->assertOk();
    }

    /** MySQL finds budi1@example.com for each of these, and for many more. */
    public function test_spellings_outside_ascii_share_one_budget(): void
    {
        $spellings = ['búdi1@example.com', "bu\u{FF44}i1@example.com", "bu\u{200B}di1@example.com", "bu\u{1}di1@example.com", 'budi❶@example.com', 'ᴮudi1@example.com'];
        $guess = fn (string $email): TestResponse => $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'wrong-password'], ['X-Cart-Token' => (string) Str::uuid()]);

        for ($i = 0; $i < 10; $i++) {
            $guess($spellings[$i % count($spellings)])->assertUnprocessable();
        }

        foreach ($spellings as $email) {
            $guess($email)->assertTooManyRequests();
        }

        $guess('BUDI1@example.com')->assertUnprocessable();
    }

    public function test_guesses_at_one_account_from_many_browsers_stop_at_its_budget(): void
    {
        $this->withProductionLimits();
        $user = User::factory()->create();

        for ($i = 0; $i < 10; $i++) {
            $this->inBrowser($this->browser())
                ->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-password'])
                ->assertRedirect();
        }

        $this->inBrowser($this->browser())
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertTooManyRequests();
        $this->assertGuest();
    }

    public function test_a_browser_rotating_its_session_still_stops_at_the_address_ceiling(): void
    {
        $this->withProductionLimits();

        for ($i = 0; $i < 60; $i++) {
            $this->inBrowser($this->browser())->post(route('register.store'))->assertRedirect();
        }

        $this->inBrowser($this->browser())->post(route('register.store'))->assertTooManyRequests();
    }

    public function test_each_verification_link_has_its_own_budget(): void
    {
        $link = static fn (User $user): string => URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->getKey(),
            'hash' => sha1($user->getEmailForVerification()),
        ]);
        $first = $link(User::factory()->unverified()->create());
        $second = $link(User::factory()->unverified()->create());

        for ($i = 0; $i < 6; $i++) {
            $this->get($first)->assertRedirect();
        }

        $this->get($first)->assertTooManyRequests();
        $this->get($second)->assertRedirect();

        // A changed signature buys a budget of its own, and `signed` refuses it.
        $this->get($first.'0')->assertForbidden();
    }

    public function test_one_browsers_panel_attempts_do_not_pause_another(): void
    {
        $this->configureShopperCpanel();
        $first = $this->browser();

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(__('shopper::pages/auth.login.failed'), $this->panelLogin($first, "staff{$i}@example.com"));
        }

        $this->assertPanelPaused($this->panelLogin($first, 'staff9@example.com'));
        $this->assertSame(__('shopper::pages/auth.login.failed'), $this->panelLogin($this->browser(), 'staff9@example.com'));
    }

    public function test_a_browser_rotating_its_session_stops_at_the_panels_address_ceiling(): void
    {
        $this->configureShopperCpanel();
        RateLimiter::increment('cpanel-login:guests:127.0.0.1', amount: 298);

        for ($i = 0; $i < 2; $i++) {
            $this->assertSame(__('shopper::pages/auth.login.failed'), $this->panelLogin($this->browser(), "nobody{$i}@example.com"));
        }

        $this->assertPanelPaused($this->panelLogin($this->browser(), 'nobody9@example.com'));
    }

    /** Shopper's own limit counts five attempts a minute per address: the panel's replaces it. */
    public function test_many_browsers_behind_one_address_never_meet_shoppers_own_pause(): void
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));

        for ($i = 0; $i < 8; $i++) {
            $this->assertSame(__('shopper::pages/auth.login.failed'), $this->panelLogin($this->browser(), "nobody{$i}@example.com"));
        }

        $this->assertNull($this->panelLogin($this->browser(), $admin->email, 'password'));
        $this->assertSame(route('shopper.dashboard'), $this->panelResponse?->json('components.0.effects.redirect'));
    }

    public function test_guesses_at_one_staff_account_from_many_browsers_stop_at_its_budget(): void
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));

        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(__('shopper::pages/auth.login.failed'), $this->panelLogin($this->browser(), $admin->email));
        }

        $this->assertPanelPaused($this->panelLogin($this->browser(), strtoupper($admin->email), 'password'));
        $this->assertGuest();
    }

    /** A browser whose session the store holds, as a first page load left it. */
    private function browser(): string
    {
        $id = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => null,
            'payload' => base64_encode((string) json_encode(['_token' => Str::random(40)])),
            'last_activity' => now()->getTimestamp(),
        ]);

        return $id;
    }

    private function inBrowser(string $session): self
    {
        $this->newProcess();
        $this->defaultCookies = [];

        return $this->withCookie((string) config('session.cookie'), $session);
    }

    private function fromAddress(string $ip): self
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    private function fromPhone(string $route, string $token, int $attempt): TestResponse
    {
        $headers = ['X-Cart-Token' => $token];

        return match ($route) {
            // Each guess names another account: only the phone's own budget counts.
            'login' => $this->postJson('/api/v1/auth/login', ['email' => "guess{$attempt}@example.com", 'password' => 'wrong-password'], $headers),
            'register' => $this->postJson('/api/v1/auth/register', [], $headers),
            'search' => $this->getJson('/api/v1/catalog/search?q=kopi', $headers),
        };
    }

    /** The production numbers of the guest forms Fortify limits (the test host has headroom). */
    private function withProductionLimits(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');
        (new FortifyServiceProvider($this->app))->boot();
        $this->app->detectEnvironment(static fn (): string => 'testing');
    }

    /**
     * Submits the /cpanel login form from $browser the way Livewire does.
     * Returns the form's email error, null when there is none.
     */
    private function panelLogin(string $browser, string $email, string $password = 'wrong-password'): ?string
    {
        $this->panelSnapshot ??= $this->panelLoginSnapshot();

        $this->panelResponse = $this->inBrowser($browser)
            ->withCredentials()
            ->withHeaders(['X-Livewire' => 'true'])
            ->postJson('/livewire/update', ['components' => [[
                'snapshot' => $this->panelSnapshot,
                'updates' => ['data.email' => $email, 'data.password' => $password],
                'calls' => [['path' => '', 'method' => 'authenticate', 'params' => []]],
            ]]])
            ->assertOk();
        $this->flushHeaders();

        return json_decode((string) $this->panelResponse->json('components.0.snapshot'), true)['memo']['errors']['data.email'][0] ?? null;
    }

    private function panelLoginSnapshot(): string
    {
        $page = $this->inBrowser($this->browser())->get(route('shopper.login', absolute: false))->assertOk();
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $matches);
        $snapshot = collect($matches[1])
            ->map(static fn (string $encoded): string => html_entity_decode($encoded, ENT_QUOTES))
            ->first(static fn (string $snapshot): bool => data_get(json_decode($snapshot, true), 'memo.name') === 'shopper-auth.login');
        $this->assertIsString($snapshot, 'the /cpanel login page carries no login component');

        return $snapshot;
    }

    private function assertPanelPaused(?string $error): void
    {
        $this->assertStringStartsWith(Str::before(__('shopper::pages/auth.login.throttled'), ':seconds'), (string) $error);
    }

    /** What one request leaves in memory stays out of the next, as between two PHP processes. */
    private function newProcess(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
    }
}
