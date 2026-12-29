<?php

declare(strict_types=1);

namespace App\Livewire\Shopper;

use App\Http\Responses\CpanelStaffLoginResponse;
use App\Models\User;
use App\Support\RateLimitClient;
use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;
use ReflectionMethod;
use Shopper\Livewire\Pages\Auth\Login;

/**
 * Shopper's /cpanel login (a final component) spends the recovery code and
 * signs the account in, which fires Login and hands the session the
 * customer's cart, before CpanelStaffLoginResponse can turn the account away.
 * This Livewire `call` hook on Login::authenticate() answers every attempt
 * on an account the panel refuses, and every credential that is not text, so
 * Shopper signs in nothing and spends nothing. Other attempts go on to Shopper.
 *
 * The hook keeps the attempt limit as well: five a minute per client and a
 * ceiling for all guests behind one address (RateLimitClient), and ten per
 * account. All are checked before any lookup and counted on every attempt
 * that is not already paused, so a paused attempt never learns that its
 * password was right. Shopper's own counter, five a minute per address, would
 * pause every staff member behind one address; it is cleared before each
 * attempt that goes on to Shopper.
 */
final class RefusePanelLoginEarly
{
    private const int CLIENT_ATTEMPTS = 5;

    private const int ACCOUNT_ATTEMPTS = 10;

    /** As the app login's ceiling. */
    private const int ADDRESS_ATTEMPTS = 300;

    public function __invoke(Component $component, string $method, array $params, mixed $context, Closure $returnEarly): void
    {
        if (! $component instanceof Login || $method !== 'authenticate') {
            return;
        }

        $limits = $this->limits($component);
        $paused = array_filter($limits, static fn (Limit $limit): bool => RateLimiter::tooManyAttempts($limit->key, $limit->maxAttempts));

        if ($paused !== []) {
            $seconds = max(array_map(static fn (Limit $limit): int => RateLimiter::availableIn($limit->key), $paused));
            $component->resetValidation();
            $component->addError('data.email', __('shopper::pages/auth.login.throttled', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]));
            $returnEarly();

            return;
        }

        foreach ($limits as $limit) {
            RateLimiter::hit($limit->key, $limit->decaySeconds);
        }

        $refusal = $this->refusal($component);

        if ($refusal === null) {
            $this->clearShopperCounter();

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

    /** @return list<Limit> */
    private function limits(Login $login): array
    {
        $limits = RateLimitClient::limits(request(), Limit::perMinute(self::CLIENT_ATTEMPTS)->by('cpanel-login:'), self::ADDRESS_ATTEMPTS);
        $email = data_get($login->data, 'email');
        $email = is_string($email) ? RateLimitClient::account($email) : '';

        if ($email !== '') {
            $limits[] = Limit::perMinute(self::ACCOUNT_ATTEMPTS)->by('cpanel-login:email:'.hash('sha256', $email));
        }

        return $limits;
    }

    /**
     * Login::authenticate() calls rateLimit() inside a closure, and the
     * counter is named after that closure: on PHP 8.4,
     * "{closure:Class::method():line}" with the line that declares it. The
     * line is read from Shopper's source; nothing is cleared when no line of
     * authenticate() calls rateLimit().
     */
    private function clearShopperCounter(): void
    {
        $method = new ReflectionMethod(Login::class, 'authenticate');
        $file = $method->getFileName();
        $lines = $file === false ? false : file($file);

        if ($lines === false) {
            return;
        }

        $start = (int) $method->getStartLine();
        $body = array_slice($lines, $start - 1, (int) $method->getEndLine() - $start + 1);

        foreach ($body as $offset => $line) {
            if (str_contains($line, 'rateLimit(')) {
                $closure = '{closure:'.Login::class.'::authenticate():'.($start + $offset).'}';
                RateLimiter::clear('livewire-rate-limiter:'.sha1(Login::class.'|'.$closure.'|'.request()->ip()));
            }
        }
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
