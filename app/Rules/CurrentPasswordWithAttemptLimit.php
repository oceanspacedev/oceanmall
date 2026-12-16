<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The account's password, asked before its sign-in email changes. Wrong
 * answers are counted per account across the storefront, the app and
 * cpanel, so a session left open cannot be used to guess it.
 */
final readonly class CurrentPasswordWithAttemptLimit implements ValidationRule
{
    private const int ATTEMPTS = 5;

    private const int DECAY_SECONDS = 600;

    public function __construct(private User $user) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $key = 'reauthenticate:'.$this->user->getKey();

        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS)) {
            $fail(__('Terlalu banyak percobaan kata sandi. Coba lagi dalam :minutes menit.', [
                'minutes' => (int) ceil(RateLimiter::availableIn($key) / 60),
            ]));

            return;
        }

        if (! is_string($value) || ! Hash::check($value, (string) $this->user->password)) {
            RateLimiter::hit($key, self::DECAY_SECONDS);
            $fail('validation.current_password')->translate();

            return;
        }

        RateLimiter::clear($key);
    }
}
