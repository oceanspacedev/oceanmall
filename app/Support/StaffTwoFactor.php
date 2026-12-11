<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider as FortifyTwoFactorProvider;
use Laravel\Fortify\Fortify;
use Shopper\Contracts\TwoFactorAuthenticationProvider as ShopperTwoFactorProvider;
use Throwable;

/**
 * The second factor a staff member holds for /cpanel: the Shopper store secret
 * (cpanel profile) or the Fortify secret (storefront security settings). The
 * `web` guard is shared by the storefront /login and /cpanel/login, so /cpanel
 * asks for "a second factor passed in this session", whichever door was used.
 */
final class StaffTwoFactor
{
    public const SESSION_KEY = 'cpanel.two_factor_passed';

    /**
     * Set when staff save a store secret and have not yet entered a code from
     * it. For this session only, the challenge shows that secret's QR and
     * takes only a code from it.
     */
    public const ENROLMENT_KEY = 'cpanel.two_factor_enrolment';

    /**
     * Shopper's key. Its login sets it after any sign-in, password-only included,
     * so it does not prove a second factor; but since Shopper 2.12 its
     * Authenticate middleware signs out a store-secret holder whose session
     * lacks it, so a factor passed here sets it too.
     */
    private const SHOPPER_SESSION_KEY = 'shopper.auth.user';

    public static function holds(User $user): bool
    {
        return filled($user->store_two_factor_secret)
            || (filled($user->two_factor_secret) && filled($user->two_factor_confirmed_at));
    }

    public static function passed(User $user): bool
    {
        return (string) session(self::SESSION_KEY) === (string) $user->getKey();
    }

    public static function markPassed(User $user): void
    {
        session()->put(self::SESSION_KEY, (string) $user->getKey());
        session()->put(self::SHOPPER_SESSION_KEY, $user->getAuthIdentifier());
        session()->forget(self::ENROLMENT_KEY);
    }

    public static function markEnrolment(User $user): void
    {
        session()->put(self::ENROLMENT_KEY, (string) $user->getKey());
    }

    public static function enrolling(User $user): bool
    {
        return (string) session(self::ENROLMENT_KEY) === (string) $user->getKey()
            && filled($user->store_two_factor_secret);
    }

    /** Drop a passed factor and any in-progress enrolment, as on disable. */
    public static function clear(): void
    {
        session()->forget([self::SESSION_KEY, self::SHOPPER_SESSION_KEY, self::ENROLMENT_KEY]);
    }

    /**
     * A current authenticator code for either secret, or an unused recovery
     * code of either kind (consumed on use). While a store secret is being set
     * up, only a code from that secret: its recovery codes were shown on
     * screen and prove nothing was scanned.
     */
    public function verify(User $user, string $code): bool
    {
        $code = trim($code);
        $totp = (string) preg_replace('/\s+/', '', $code);
        $isTotp = preg_match('/^\d{6}$/', $totp) === 1;

        try {
            if ($isTotp && filled($user->store_two_factor_secret)
                && resolve(ShopperTwoFactorProvider::class)->verify(decrypt($user->store_two_factor_secret), $totp)) {
                return true;
            }

            if (self::enrolling($user)) {
                return false;
            }

            if ($isTotp && filled($user->two_factor_secret) && filled($user->two_factor_confirmed_at)
                && resolve(FortifyTwoFactorProvider::class)->verify(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), $totp)) {
                return true;
            }

            foreach ($user->getStoreAuthenticationRecoveryCodes() ?? [] as $candidate) {
                if (is_string($candidate) && hash_equals($candidate, $code)) {
                    $user->replaceStoreAuthenticationRecoveryCode($candidate);

                    return true;
                }
            }

            if (filled($user->two_factor_recovery_codes)) {
                foreach ($user->recoveryCodes() as $candidate) {
                    if (is_string($candidate) && hash_equals($candidate, $code)) {
                        $user->replaceRecoveryCode($candidate);

                        return true;
                    }
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        return false;
    }
}
