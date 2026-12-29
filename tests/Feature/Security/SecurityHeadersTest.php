<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Other sites cannot frame the storefront, the account pages or /cpanel, and no
 * response is content-sniffed (uploaded proofs and evidence included) (D-L5-6).
 */
final class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    private function assertHardened(TestResponse $response): void
    {
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeaderMissing('Content-Security-Policy');
        $this->assertStringContainsString("frame-ancestors 'self'", (string) $response->headers->get('Content-Security-Policy-Report-Only'));
    }

    public function test_storefront_account_cpanel_and_api_responses_carry_the_headers(): void
    {
        $this->withoutVite();

        $this->assertHardened($this->get('/login'));
        $this->assertHardened($this->get(route('shopper.login')));
        $this->assertHardened($this->actingAs(User::factory()->create())->get(route('account.orders')));
        $this->assertHardened($this->getJson('/api/v1/catalog/categories'));
    }

    public function test_only_the_production_host_may_be_indexed(): void
    {
        $this->getJson('/api/v1/catalog/categories')->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $this->app->instance('env', 'production');

        $this->getJson('/api/v1/catalog/categories')->assertHeaderMissing('X-Robots-Tag');
    }

    /** The policy is reported, never enforced, so it cannot block a page that loads a script or image it does not name. */
    public function test_the_content_security_policy_is_reported_only(): void
    {
        $this->withoutVite();

        $policy = (string) $this->get('/login')->assertOk()->assertHeaderMissing('Content-Security-Policy')->headers->get('Content-Security-Policy-Report-Only');

        $this->assertStringContainsString("default-src 'self'", $policy);
        $this->assertStringContainsString("object-src 'none'", $policy);
    }

    public function test_only_the_production_host_tells_browsers_to_keep_to_https(): void
    {
        $this->withoutVite();
        $this->get('/login')->assertHeaderMissing('Strict-Transport-Security');

        $this->app->instance('env', 'production');

        $this->get('/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        $this->getJson('/api/v1/catalog/categories')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_a_response_that_sets_its_own_value_keeps_it(): void
    {
        Route::get('/_l5-own-frame-policy', static fn () => response('x')->header('X-Frame-Options', 'DENY'));

        $this->get('/_l5-own-frame-policy')->assertHeader('X-Frame-Options', 'DENY');
    }
}
