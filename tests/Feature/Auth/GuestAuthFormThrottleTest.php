<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Providers\FortifyServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The registration and password reset forms are limited per client
 * (RateLimitClient). The limit was written down but reached no route: 70
 * posts in a few seconds all passed.
 */
final class GuestAuthFormThrottleTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('forms')]
    public function test_a_guest_form_sent_too_often_is_refused(string $route, string $limiter): void
    {
        $this->spendTheMinute($route);

        $this->from('/')->post(route($route), ['email' => 'bukan-email'], ['X-Inertia' => 'true'])
            ->assertSessionHasErrors('throttle');
    }

    #[DataProvider('forms')]
    public function test_the_cached_routes_carry_the_limit_too(string $route, string $limiter): void
    {
        $cached = $this->app['router']->getRoutes()->compile();

        $this->assertContains('throttle:'.$limiter, $cached['attributes'][$route]['action']['middleware']);
    }

    /** Buyers behind one address share it: a busy sign-up form must not close the reset form. */
    public function test_each_form_counts_on_its_own(): void
    {
        $this->spendTheMinute('register.store');

        $this->post(route('password.email'), ['email' => 'bukan-email'])->assertSessionHasErrors('email');
        $this->post(route('password.update'), ['email' => 'bukan-email'])->assertSessionHasErrors('password');
    }

    public function test_a_shared_address_asks_more_reset_links_than_one_email_may(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');
        (new FortifyServiceProvider($this->app))->boot();
        $this->app->detectEnvironment(static fn (): string => 'testing');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(route('password.email'), ['email' => 'Budi@example.com'])->assertOk();
        }

        $this->postJson(route('password.email'), ['email' => 'budi@example.com'])->assertTooManyRequests();
        $this->postJson(route('password.email'), ['email' => 'sari@example.com'])->assertOk();
    }

    /** @return iterable<string, array{string, string}> */
    public static function forms(): iterable
    {
        yield 'register' => ['register.store', 'register'];
        yield 'ask for a reset link' => ['password.email', 'password-reset-link'];
        yield 'set the new password' => ['password.update', 'password-reset'];
    }

    private function spendTheMinute(string $route): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->post(route($route), ['email' => 'bukan-email']);
        }
    }
}
