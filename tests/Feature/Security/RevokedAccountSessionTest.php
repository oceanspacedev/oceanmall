<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\Product;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartAddress;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Enum\AddressType;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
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

    private const STREET = 'Jl. Kenanga 17';

    private ?string $sessionFiles = null;

    private bool $panelConfigured = false;

    /** @return array<string, array{string}> */
    public static function sessionDrivers(): array
    {
        return [
            'database' => ['database'],
            'file' => ['file'],
        ];
    }

    /** @return array<string, array{string, string}> */
    public static function revokedSessions(): array
    {
        return [
            'suspended, database' => ['suspend', 'database'],
            'suspended, file' => ['suspend', 'file'],
            'anonymized, database' => ['anonymize', 'database'],
            'anonymized, file' => ['anonymize', 'file'],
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

        $this->revoke($customer, 'anonymize');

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

        $this->browse($rememberOnly, '/account/orders')
            ->assertRedirect(route('login'))
            ->assertCookieExpired($recaller);
        $this->assertGuest();
    }

    /**
     * The session of a revoked customer held their cart, and the cart its
     * delivery address. The cart pages read the cart from the session alone,
     * so the session itself has to end, not only the sign-in.
     */
    #[DataProvider('revokedSessions')]
    public function test_the_old_session_of_a_revoked_customer_shows_no_cart(string $revocation, string $driver): void
    {
        $this->useSessionDriver($driver);
        $customer = $this->customer();
        $cart = $this->cartWithAddress($customer);
        $cookies = $this->signIn($customer, remember: true);
        $this->browse($cookies, '/cart')
            ->assertOk()
            ->assertSee(self::STREET)
            ->assertInertia(fn (Assert $page) => $page->where('cart.id', $cart->id));

        $this->revoke($customer, $revocation);

        $response = $this->browse($cookies, '/cart')
            ->assertOk()
            ->assertDontSee(self::STREET)
            ->assertInertia(fn (Assert $page) => $page->where('cart', null))
            ->assertCookieExpired(Auth::guard('web')->getRecallerName());
        $this->assertGuest();
        $session = (string) config('session.cookie');
        $this->assertNotSame($cookies[$session], $response->getCookie($session)?->getValue(), 'the old session id is still in use');

        $this->browse($cookies, '/cart')->assertInertia(fn (Assert $page) => $page->where('cart', null));
    }

    /**
     * A server-side session that reached a storefront request while the
     * account was suspended is gone for good. One that reached none then signs
     * in again after the unsuspend (an owner decision, final-fixes.md).
     */
    #[DataProvider('sessionDrivers')]
    public function test_a_session_ended_during_the_suspension_stays_ended_after_it(string $driver): void
    {
        $this->useSessionDriver($driver);
        $customer = $this->customer();
        $cookies = $this->signIn($customer);

        $customer->fresh()?->suspend();
        $this->browse($cookies, '/account/orders')->assertRedirect(route('login'));
        $customer->fresh()?->unsuspend();

        $this->browse($cookies, '/account/orders')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    #[DataProvider('sessionDrivers')]
    public function test_the_old_session_of_a_suspended_customer_cannot_change_their_cart(string $driver): void
    {
        $this->useSessionDriver($driver);
        $customer = $this->customer();
        $line = $this->cartWithAddress($customer)->lines()->sole();
        $cookies = $this->signIn($customer);
        $this->browse($cookies, "/cart/{$line->id}", 'PATCH', ['quantity' => 2])->assertSessionHasNoErrors();
        $this->assertSame(2, (int) $line->fresh()?->quantity);

        $customer->fresh()?->suspend();

        $this->browse($cookies, "/cart/{$line->id}", 'PATCH', ['quantity' => 3])->assertRedirect();
        $this->assertSame(2, (int) $line->fresh()?->quantity);
        $this->browse($cookies, '/cart')->assertInertia(fn (Assert $page) => $page->where('cart', null));
    }

    /** @return array<string, array{string}> */
    public static function panelRefusals(): array
    {
        return [
            'suspended customer' => ['suspend'],
            'anonymized customer' => ['anonymize'],
            'storefront customer' => ['none'],
        ];
    }

    /**
     * Shopper's /cpanel login signed the account in, which hands the session
     * the customer's cart, and only then asked whether the panel takes the
     * account. Its refusal signed out again and left the cart to the guest.
     */
    #[DataProvider('panelRefusals')]
    public function test_a_panel_login_the_panel_refuses_leaves_no_cart_in_the_session(string $revocation): void
    {
        $this->useSessionDriver('database');
        $this->configurePanel();
        $customer = $this->customer();
        $this->cartWithAddress($customer);

        if ($revocation !== 'none') {
            $this->revoke($customer, $revocation);
        }

        $logins = collect();
        Event::listen(Login::class, static fn (Login $event) => $logins->push($event->user->getAuthIdentifier()));

        [$response, $cookies] = $this->panelLogin((string) $customer->fresh()?->email);

        $this->assertSame([match ($revocation) {
            'suspend' => __('Your staff account has been suspended.'),
            'anonymize' => __('shopper::pages/auth.login.failed'),
            'none' => __('This account cannot access the store operations panel.'),
        }], json_decode((string) $response->json('components.0.snapshot'), true)['memo']['errors']['data.email'] ?? null);
        $this->assertSame([], $logins->all(), 'the refused panel login fired Login');

        $this->browse($cookies, '/cart')
            ->assertOk()
            ->assertDontSee(self::STREET)
            ->assertInertia(fn (Assert $page) => $page->where('cart', null));
        $this->assertGuest();
    }

    public function test_a_staff_member_still_signs_in_through_the_panel_form(): void
    {
        $this->useSessionDriver('database');
        $this->configurePanel();
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));
        $logins = collect();
        Event::listen(Login::class, static fn (Login $event) => $logins->push($event->user->getAuthIdentifier()));

        [$response, $cookies] = $this->panelLogin($admin->email);

        $this->assertSame(route('shopper.dashboard'), $response->json('components.0.effects.redirect'));
        $this->assertSame([$admin->id], $logins->all());
        $this->browse($cookies, route('shopper.dashboard', absolute: false))->assertOk();
    }

    /**
     * A guest session still holding a customer's cart, such as one left by a
     * refused panel login before that refusal moved ahead of the sign-in, shows
     * no cart. A guest's own cart is unaffected.
     */
    public function test_a_guest_session_shows_only_a_guest_cart(): void
    {
        $customer = $this->customer();
        $customerCart = $this->cartWithAddress($customer);
        $guestCart = Cart::query()->create(['currency_code' => 'IDR']);
        $cartKey = (string) config('shopper.cart.session.key', 'shopper_cart');

        $this->withSession([$cartKey => $customerCart->id])
            ->get('/cart')
            ->assertOk()
            ->assertDontSee(self::STREET)
            ->assertInertia(fn (Assert $page) => $page->where('cart', null));

        $this->startNewProcess();
        $this->flushSession();

        $this->withSession([$cartKey => $guestCart->id])
            ->get('/cart')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('cart.id', $guestCart->id));
    }

    private function configurePanel(): void
    {
        if (! $this->panelConfigured) {
            $this->configureShopperCpanel();
            $this->panelConfigured = true;
        }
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

        $cookies = $this->cookiesOf($response);
        $this->assertArrayHasKey((string) config('session.cookie'), $cookies);

        return $cookies;
    }

    /**
     * Submits the /cpanel login form the way a browser does: the page hands
     * out the component, Livewire posts the typed credentials back.
     *
     * @return array{TestResponse, array<string, string>} the update response, and the cookies the browser keeps
     */
    private function panelLogin(string $email): array
    {
        $page = $this->browse([], route('shopper.login', absolute: false))->assertOk();
        $cookies = $this->cookiesOf($page);

        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $matches);
        $snapshot = collect($matches[1])
            ->map(static fn (string $encoded): string => html_entity_decode($encoded, ENT_QUOTES))
            ->first(static fn (string $snapshot): bool => data_get(json_decode($snapshot, true), 'memo.name') === 'shopper-auth.login');
        $this->assertNotNull($snapshot, 'the /cpanel login page carries no login component');

        $this->startNewProcess();
        $this->defaultCookies = [];
        $response = $this->withCookies($cookies)
            ->withCredentials()
            ->withHeaders(['X-Livewire' => 'true'])
            ->postJson('/livewire/update', ['components' => [[
                'snapshot' => $snapshot,
                'updates' => ['data.email' => $email, 'data.password' => 'password'],
                'calls' => [['path' => '', 'method' => 'authenticate', 'params' => []]],
            ]]])
            ->assertOk();

        return [$response, [...$cookies, ...$this->cookiesOf($response)]];
    }

    /** @return array<string, string> */
    private function cookiesOf(TestResponse $response): array
    {
        $cookies = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = (string) $response->getCookie($cookie->getName())?->getValue();
        }

        return $cookies;
    }

    private function revoke(User $customer, string $revocation): void
    {
        if ($revocation === 'suspend') {
            $customer->fresh()?->suspend();

            return;
        }

        $this->configurePanel();
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));
        Livewire::actingAs($admin)
            ->test(Show::class, ['user' => $customer->id])
            ->callAction('anonymize');
        $this->assertStringEndsWith('@anonymized.local', (string) $customer->fresh()?->email);
    }

    /** An open cart of the customer's, which the login puts in the session. */
    private function cartWithAddress(User $customer): Cart
    {
        $country = Country::query()->where('cca2', 'ID')->first()
            ?? Country::factory()->create(['cca2' => 'ID', 'name' => 'Indonesia']);
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $product->mutateStock(Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id])->id, 10);
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $customer->id]);
        CartLine::query()->create([
            'cart_id' => $cart->id,
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'quantity' => 1,
            'unit_price_amount' => 50000,
        ]);
        CartAddress::query()->create([
            'cart_id' => $cart->id,
            'country_id' => $country->id,
            'type' => AddressType::Shipping,
            'first_name' => 'Rina',
            'last_name' => 'Pratiwi',
            'address_1' => self::STREET,
            'city' => 'Jakarta Pusat',
            'state' => 'DKI Jakarta',
            'postal_code' => '10110',
            'phone' => '081298765432',
        ]);

        return $cart;
    }

    /**
     * @param  array<string, string>  $cookies
     * @param  array<string, mixed>  $data
     */
    private function browse(array $cookies, string $uri, string $method = 'GET', array $data = []): TestResponse
    {
        $this->startNewProcess();
        $this->defaultCookies = [];

        return $this->withCookies($cookies)->call($method, $uri, $data, $this->prepareCookiesForRequest());
    }

    private function startNewProcess(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
    }
}
