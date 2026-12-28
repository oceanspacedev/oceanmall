<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The accounts whose password is written in this repository: the demo
 * administrator (StoreConfigSeeder) and the test customer (TestCustomerSeeder).
 *
 * They are seeded only where nobody else reaches the login page: outside
 * production AND with an APP_URL on a local development host. A shared host
 * (staging, a demo server) is outside production too, often with
 * APP_ENV=local, and there the documented password is a public one.
 */
final class DemoAccounts
{
    public const string PASSWORD = 'password123';

    public const string ADMIN = 'admin@oceanmall.test';

    public const string CUSTOMER = 'customer@oceanmall.test';

    /**
     * Whether this installation may hold an account with the documented password.
     */
    public static function allowedHere(): bool
    {
        return ! app()->isProduction() && self::isLocalHost((string) config('app.url'));
    }

    /**
     * A host only the developer's own machine answers for: localhost, a
     * loopback address, *.localhost or *.test. A LAN address or name is not
     * one (the office network reaches it), and neither is a URL without a host.
     */
    public static function isLocalHost(string $url): bool
    {
        $host = mb_strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));

        if ($host === '') {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host === '::1' || str_starts_with($host, '127.');
        }

        return $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.test');
    }

    /**
     * The login a script signs in with on $baseUrl: the one it was given, or
     * the test customer on a local development host. Null for a shared host
     * without one: the test customer is not seeded there.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function customerLogin(string $baseUrl, string $email, string $password): ?array
    {
        if ($email !== '' && $password !== '') {
            return [$email, $password];
        }

        if (! self::isLocalHost($baseUrl)) {
            return null;
        }

        return [$email !== '' ? $email : self::CUSTOMER, $password !== '' ? $password : self::PASSWORD];
    }

    /**
     * The demo accounts this database holds, by their seeded address.
     *
     * @return Collection<int, User>
     */
    public static function seeded(): Collection
    {
        return User::query()
            ->whereIn('email', [self::ADMIN, self::CUSTOMER])
            ->orderBy('id')
            ->get()
            ->values();
    }

    /**
     * The accounts that have the documented password: the demo accounts, and
     * any staff account (a demo administrator renamed to its user's own
     * address keeps the password, and so does a colleague created with it).
     * Customers other than the test customer are not read: a shop has many,
     * and their password is their own.
     *
     * @return Collection<int, User>
     */
    public static function exposed(): Collection
    {
        $customerRole = (string) (config('shopper.admin.roles.user') ?: 'user');

        return User::query()
            ->where(static fn ($query) => $query
                ->whereIn('email', [self::ADMIN, self::CUSTOMER])
                ->orWhereHas('roles', static fn ($roles) => $roles->where('name', '<>', $customerRole)))
            ->orderBy('id')
            ->get()
            ->filter(self::hasDocumentedPassword(...))
            ->values();
    }

    /**
     * A second factor is enrolled, for the storefront or for /cpanel.
     */
    public static function hasSecondFactor(User $user): bool
    {
        return filled($user->two_factor_secret) || filled($user->store_two_factor_secret);
    }

    public static function hasDocumentedPassword(User $user): bool
    {
        // password_verify, not Hash::check: a hash of another algorithm
        // makes the hasher throw, and it only has to answer "no" here.
        return password_verify(self::PASSWORD, (string) $user->getAuthPassword());
    }

    /**
     * Gives the account a random password and returns it (the only time it is
     * readable). Its app tokens are deleted (User::booted()), its other web
     * sessions end on their next request (AuthenticateWebSession compares the
     * password hash) and its remember-me cookies stop matching.
     *
     * Its second factor is removed too, storefront and /cpanel: while the
     * password was public anybody could enrol one, and the new password would
     * then open nothing for the account's own user.
     */
    public static function rotate(User $user): string
    {
        $password = Str::password(24, symbols: false);

        $user->forceFill([
            'password' => $password,
            'remember_token' => Str::random(60),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'store_two_factor_secret' => null,
            'store_two_factor_recovery_codes' => null,
        ])->save();

        return $password;
    }
}
