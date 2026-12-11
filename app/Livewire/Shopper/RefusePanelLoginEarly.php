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
 * This Livewire `call` hook on Login::authenticate() answers every attempt
 * on an account the panel refuses, and every credential that is not text, so
 * Shopper signs in nothing and spends nothing. Other attempts go on to Shopper.
 *
 * The hook keeps the attempt limit as well, because Shopper's own counter is
 * keyed by a closure name it cannot read. It counts every attempt and pauses
 * before any lookup, so a paused attempt never learns that its password was
 * right. Shopper's counter starts later and can outlast it by a few seconds;
 * that only shows Shopper's own pause message.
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

        if ($refusal === null) {
            return;
        }

        // A generic failure touches the form exactly as Shopper's own wrong
        // password does, so it cannot tell a refused account from an unknown
        // email. Only a refusal that names its reason leaves the challenge.
        if ($refusal !== __('shopper::pages/auth.login.failed')) {
            $component->resetChallenge();
        }

        $component->addError('data.email', $refusal);
        $returnEarly();
    }

    /**
     * The answer for an attempt the panel turns away, or null to let Shopper
     * run. A refused account is answered here whether its password is right
     * or wrong, so both cost one lookup and one hash check and Shopper never
     * signs it in. A credential that is not text fails closed: Shopper's form
     * lets a number through and its hash check would coerce it.
     */
    private function refusal(Login $login): ?string
    {
        $email = data_get($login->data, 'email');
        $password = data_get($login->data, 'password');

        if (($email !== null && ! is_string($email)) || ($password !== null && ! is_string($password))) {
            return __('shopper::pages/auth.login.failed');
        }

        if ($email === null || $password === null) {
            return null; // Shopper's form validation reports the empty field.
        }

        // Login::validateCredentials() looks the account up the same way.
        $user = User::query()->where('email', $email)->first();
        $refusal = $user instanceof User ? CpanelStaffLoginResponse::refusal($user) : null;

        if ($refusal === null) {
            return null;
        }

        return Hash::check($password, (string) $user->password) ? $refusal : __('shopper::pages/auth.login.failed');
    }
}
