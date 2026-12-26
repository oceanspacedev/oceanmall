<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The registration and password reset forms are limited per address. The limit
 * was written down but reached no route: 70 posts in a few seconds all passed.
 */
final class GuestAuthFormThrottleTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('forms')]
    public function test_a_guest_form_sent_too_often_is_refused(string $route): void
    {
        $this->spendTheMinute($route);

        $this->from('/')->post(route($route), ['email' => 'budi@example.com'], ['X-Inertia' => 'true'])
            ->assertSessionHasErrors('throttle');
    }

    #[DataProvider('forms')]
    public function test_the_cached_routes_carry_the_limit_too(string $route): void
    {
        $cached = $this->app['router']->getRoutes()->compile();

        $this->assertContains('throttle:auth', $cached['attributes'][$route]['action']['middleware']);
    }

    /** @return iterable<string, array{string}> */
    public static function forms(): iterable
    {
        yield 'register' => ['register.store'];
        yield 'ask for a reset link' => ['password.email'];
        yield 'set the new password' => ['password.update'];
    }

    private function spendTheMinute(string $route): void
    {
        $limit = RateLimiter::limiter('auth')(request());

        for ($i = 0; $i < $limit->maxAttempts; $i++) {
            $this->post(route($route), ['email' => 'bukan-email'])->assertSessionHasErrors('email');
        }
    }
}
