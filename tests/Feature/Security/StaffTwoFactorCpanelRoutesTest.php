<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Setting;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Shopper registers some /cpanel pages (forbidden, initialize, its sign-in
 * pages) outside the route group whose middleware the app configures. A staff
 * member who holds a second factor and has not passed it in this session must
 * be sent to the challenge from every one of them (review l5b-w3).
 */
final class StaffTwoFactorCpanelRoutesTest extends TestCase
{
    use RefreshDatabase;

    private function holderWhoHasNotPassed(): User
    {
        $this->configureShopperCpanel();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin = User::factory()->create([
            'store_two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'),
            'store_two_factor_recovery_codes' => encrypt(json_encode(['cpanel-recovery-one'])),
        ]);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }

    public function test_the_forbidden_and_initialize_pages_ask_for_the_code_first(): void
    {
        $this->actingAs($this->holderWhoHasNotPassed());

        $this->get(route('shopper.forbidden'))->assertRedirect(route('cpanel.two-factor.show'));
        $this->get(route('shopper.initialize'))->assertRedirect(route('cpanel.two-factor.show'));
    }

    public function test_every_cpanel_page_without_parameters_asks_for_the_code_first(): void
    {
        $this->actingAs($this->holderWhoHasNotPassed());
        $prefix = trim((string) config('shopper.admin.prefix', 'cpanel'), '/');

        $uris = collect(Router::getRoutes()->getRoutes())
            ->filter(static fn (Route $route): bool => in_array('GET', $route->methods(), true)
                && ($route->uri() === $prefix || str_starts_with($route->uri(), $prefix.'/'))
                && preg_match('/\{[^}?]+\}/', $route->uri()) !== 1
                && ! in_array($route->getName(), ['shopper.asset', 'cpanel.two-factor.show'], true))
            ->map(static fn (Route $route): string => '/'.$route->uri())
            ->values();

        $this->assertContains('/'.$prefix.'/forbidden', $uris);

        $notAsked = $uris->mapWithKeys(function (string $uri): array {
            $response = $this->get($uri);

            return [$uri => $response->isRedirect(route('cpanel.two-factor.show'))
                ? null
                : trim($response->status().' '.$response->headers->get('Location', ''))];
        })->filter();

        $this->assertSame([], $notAsked->all());
    }

    /**
     * @param  list<array{path: string, method: string, params: list<mixed>}>  $calls
     * @param  array<string, mixed>  $updates
     */
    private function livewire(TestResponse $page, string $component, array $calls, array $updates = []): TestResponse
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $matches);
        $snapshot = collect($matches[1])
            ->map(static fn (string $encoded): string => html_entity_decode($encoded, ENT_QUOTES))
            ->first(static fn (string $json): bool => data_get(json_decode($json, true), 'memo.name') === $component);
        $this->assertIsString($snapshot, "{$component} is not on the page");

        $response = $this->withHeader('X-Livewire', 'true')->postJson('/livewire/update', [
            'components' => [['snapshot' => $snapshot, 'updates' => $updates ?: new \stdClass, 'calls' => $calls]],
        ]);
        $this->flushHeaders();

        return $response;
    }

    public function test_the_first_administrator_of_a_new_store_sets_up_a_factor_then_the_store(): void
    {
        config()->set('shopper.auth.require_two_factor', true);
        config()->set('shopper.auth.2fa_enabled', true);
        $this->configureShopperCpanel();
        Setting::query()->whereIn('key', ['email', 'street_address'])->delete();
        Cache::flush();
        $currency = Currency::factory()->create(['code' => 'IDR', 'name' => 'Rupiah', 'symbol' => 'Rp', 'format' => 'Rp1.234']);
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

        // The factor first: the wizard is not offered before it.
        $this->get(route('shopper.dashboard'))->assertRedirect(route('shopper.profile'));
        $this->get(route('shopper.initialize'))->assertRedirect(route('shopper.profile'));
        $profile = $this->get(route('shopper.profile'))->assertOk();
        $this->livewire($profile, 'shopper-account.two-factor', [['path' => '', 'method' => 'enableTwoFactorAuthentication', 'params' => []]])
            ->assertOk();

        $this->get(route('shopper.dashboard'))->assertRedirect(route('cpanel.two-factor.show'));
        $code = (new Google2FA)->getCurrentOtp(decrypt($admin->refresh()->store_two_factor_secret));
        $this->post(route('cpanel.two-factor.store'), ['code' => $code])->assertRedirect(route('shopper.dashboard'));

        $this->get(route('shopper.dashboard'))->assertRedirect(route('shopper.initialize'));
        $wizard = $this->get(route('shopper.initialize'))->assertOk();
        $this->livewire($wizard, 'shopper-initialize-wizard', [['path' => '', 'method' => 'save', 'params' => []]], [
            'data.name' => 'OceanMall',
            'data.email' => 'store@example.com',
            'data.currencies' => [(string) $currency->id],
            'data.default_currency_id' => (string) $currency->id,
            'data.street_address' => 'Jl. Test 1',
            'data.postal_code' => '12345',
            'data.city' => 'Jakarta',
        ])->assertOk();

        Cache::flush();
        $this->assertSame('store@example.com', shopper_setting('email'));
        $this->get(route('shopper.dashboard'))->assertOk();
    }

    public function test_shopper_assets_stay_reachable(): void
    {
        $this->actingAs($this->holderWhoHasNotPassed());

        $response = $this->get(route('shopper.asset', ['file' => 'missing.css']));

        $this->assertFalse($response->isRedirect(route('cpanel.two-factor.show')));
    }
}
