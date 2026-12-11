<?php

declare(strict_types=1);

namespace App\Livewire\Shopper;

use App\Http\Responses\CpanelStaffLoginResponse;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;
use Shopper\Livewire\Pages\Auth\Login;

/**
 * Shopper's /cpanel login (a final component) spends the recovery code and
 * signs the account in, which fires Login and hands the session the
 * customer's cart, before CpanelStaffLoginResponse can turn the account away.
 * This Livewire `call` hook on Login::authenticate() answers first for a
 * correct password of an account the panel refuses, so Shopper signs in
 * nothing and spends nothing. Every other attempt goes on to Shopper.
 *
 * The hook keeps the attempt limit as well, because Shopper's own counter is
 * keyed by a closure name it cannot read. It counts every attempt, so it
 * pauses guessing no later than Shopper would, and a paused attempt never
 * learns that its password was right.
 */
final class RefusePanelLoginEarly
{
    /** As Login::authenticate(): five attempts a minute per IP. */
    private const ATTEMPTS = 5;

    public function __invoke(Component $component, string $method, array $params, mixed $context, Closure $returnEarly): void
    {
        if (! $component instanceof Login || $method !== 'authenticate') {
            return;
        }

        $key = 'cpanel-login:'.request()->ip();

        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($key);
            $component->resetValidation();
            $component->addError('data.email', __('shopper::pages/auth.login.throttled', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]));
            $returnEarly();

            return;
        }

        RateLimiter::hit($key);
        $refusal = $this->refusal($component);

        if ($refusal !== null) {
            $component->resetChallenge();
            $component->addError('data.email', $refusal);
            $returnEarly();
        }
    }

    private function refusal(Login $login): ?string
    {
        $email = data_get($login->data, 'email');
        $password = data_get($login->data, 'password');
        // Login::validateCredentials() looks the account up the same way.
        $user = is_string($email) ? User::query()->where('email', $email)->first() : null;
        $refusal = $user instanceof User ? CpanelStaffLoginResponse::refusal($user) : null;

        return $refusal !== null && is_string($password) && Hash::check($password, (string) $user->password)
            ? $refusal
            : null;
    }
}
