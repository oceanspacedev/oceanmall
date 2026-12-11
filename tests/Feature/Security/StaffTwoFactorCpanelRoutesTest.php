<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route as Router;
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

    public function test_staff_setting_up_a_new_store_without_a_factor_reach_initialize_without_a_loop(): void
    {
        config()->set('shopper.auth.require_two_factor', true);
        $this->configureShopperCpanel();
        Setting::query()->whereIn('key', ['email', 'street_address'])->delete();
        Cache::flush();
        $admin = User::factory()->create();
        $admin->assignRole(config('shopper.admin.roles.admin'));
        $this->actingAs($admin);

        $this->get(route('shopper.profile'))->assertRedirect(route('shopper.initialize'));
        $this->get(route('shopper.initialize'))->assertOk();
    }

    public function test_shopper_assets_stay_reachable(): void
    {
        $this->actingAs($this->holderWhoHasNotPassed());

        $response = $this->get(route('shopper.asset', ['file' => 'missing.css']));

        $this->assertFalse($response->isRedirect(route('cpanel.two-factor.show')));
    }
}
