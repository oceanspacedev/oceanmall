<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Other sites cannot frame the storefront, the account pages or /cpanel, and no
 * response is content-sniffed (uploaded proofs and evidence included) (D-L5-6).
 */
final class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    private function assertHardened(\Illuminate\Testing\TestResponse $response): void
    {
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_storefront_account_cpanel_and_api_responses_carry_the_headers(): void
    {
        $this->withoutVite();

        $this->assertHardened($this->get('/login'));
        $this->assertHardened($this->get(route('shopper.login')));
        $this->assertHardened($this->actingAs(User::factory()->create())->get(route('account.orders')));
        $this->assertHardened($this->getJson('/api/v1/catalog/categories'));
    }

    public function test_a_response_that_sets_its_own_value_keeps_it(): void
    {
        Route::get('/_l5-own-frame-policy', static fn () => response('x')->header('X-Frame-Options', 'DENY'));

        $this->get('/_l5-own-frame-policy')->assertHeader('X-Frame-Options', 'DENY');
    }
}
