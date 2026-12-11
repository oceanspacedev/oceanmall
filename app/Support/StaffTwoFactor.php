<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider as FortifyTwoFactorProvider;
use Laravel\Fortify\Fortify;
use Shopper\Actions\Auth\RecoveryCode;
use Shopper\Contracts\TwoFactorAuthenticationProvider as ShopperTwoFactorProvider;
use Shopper\Events\TwoFactor\TwoFactorAuthenticationEnabled;
use Throwable;

/**
 * The second factor a staff member holds for /cpanel: the Shopper store secret
 * (cpanel profile) or the Fortify secret (storefront security settings). The
 * `web` guard is shared by the storefront /login and /cpanel/login, so /cpanel
 * asks for "a second factor passed in this session", whichever door was used.
 *
 * A pending store secret is not confirmed. Promoting it regenerates only the
 * current session (the challenge controller does that). It does not revoke
 * other sessions or Sanctum tokens: the token listener is Fortify's
 * TwoFactorAuthenticationConfirmed, and this path does not dispatch that event.
 * Legacy rows that already have store_two_factor_secret are treated as
 * confirmed, because the pending columns cannot tell an old unconfirmed
 * attempt from a factor that was proved. Both choices are open rollout
 * decisions and are not implemented here.
 */
final class StaffTwoFactor
{
    public const SESSION_KEY = 'cpanel.two_factor_passed';

    /**
     * Set when staff save a store secret and have not yet entered a code from
     * it. The challenge may show that secret's QR for this session only.
     */
    public const ENROLMENT_KEY = 'cpanel.two_factor_enrolment';

    /**
     * Shopper's key. Its login sets it after any sign-in, password-only included,
     * so it does not prove a second factor; but since Shopper 2.12 its
     * Authenticate middleware signs out a store-secret holder whose session
     * lacks it, so a factor passed here sets it too.
     */
    private const SHOPPER_SESSION_KEY = 'shopper.auth.user';

    public static function hasConfirmedFactor(User $user): bool
    {
        return filled($user->store_two_factor_secret)
            || (filled($user->two_factor_secret) && filled($user->two_factor_confirmed_at));
    }

    /** A new store secret is waiting for its own authenticator code. */
    public static function hasPendingStoreSecret(User $user): bool
    {
        return filled($user->store_two_factor_pending_secret);
    }

    /**
     * Enrolment has started and no already-confirmed factor can open the panel.
     * Profile stays reachable so the attempt can be cancelled.
     */
    public static function pendingStoreOnly(User $user): bool
    {
        return self::hasPendingStoreSecret($user) && ! self::hasConfirmedFactor($user);
    }

    public static function holds(User $user): bool
    {
        return self::hasConfirmedFactor($user) || self::hasPendingStoreSecret($user);
    }

    public static function passed(User $user): bool
    {
        return (string) session(self::SESSION_KEY) === (string) $user->getKey();
    }

    public static function markPassed(User $user): void
    {
        session()->put(self::SESSION_KEY, (string) $user->getKey());
        session()->put(self::SHOPPER_SESSION_KEY, $user->getAuthIdentifier());

        // Passing the factor already on the account must not drop this
        // session's authority to finish a replacement it started.
        if (! self::hasPendingStoreSecret($user)) {
            session()->forget(self::ENROLMENT_KEY);
        }
    }

    public static function attemptId(User $user): ?string
    {
        return self::hasPendingStoreSecret($user)
            ? hash('sha256', $user->getKey().':'.$user->store_two_factor_pending_secret)
            : null;
    }

    /**
     * Start enrolment without treating this session as already passed.
     * Shopper's own session key is left in place: clearing it signs out a
     * staff member who still holds a confirmed store secret.
     */
    public static function beginEnrolment(User $user): void
    {
        session()->put(self::ENROLMENT_KEY, [
            'attempt' => self::attemptId($user),
            'until' => now()->addMinutes(15)->timestamp,
        ]);
        session()->forget(self::SESSION_KEY);
    }

    public static function enrolling(User $user): bool
    {
        $attempt = self::attemptId($user);
        $grant = session(self::ENROLMENT_KEY);

        return $attempt !== null && is_array($grant)
            && ($grant['until'] ?? 0) > now()->timestamp
            && hash_equals($attempt, $grant['attempt'] ?? '');
    }

    /** Provision and grant exactly the ciphertext written here, never a later refresh. */
    public static function provision(User $user, ?string $restartAttempt = null): void
    {
        $attempt = self::locked($user, static function (User $locked) use ($restartAttempt): User {
            if ($restartAttempt !== null) {
                abort_unless(self::pendingStoreOnly($locked) && self::attemptId($locked) === $restartAttempt, 403);
            } else {
                abort_if(self::hasConfirmedFactor($locked) && ! self::passed($locked), 403);
                abort_if(self::pendingStoreOnly($locked) && ! self::enrolling($locked), 403);
            }
            $locked->forceFill([
                'store_two_factor_pending_secret' => encrypt(resolve(ShopperTwoFactorProvider::class)->generateSecretKey()),
                'store_two_factor_pending_recovery_codes' => encrypt(json_encode(Collection::times(8, fn () => RecoveryCode::generate())->all())),
            ])->save();

            return $locked;
        });
        self::beginEnrolment($attempt);
    }

    /** Drop a passed factor and any in-progress enrolment, as on disable. */
    public static function clear(): void
    {
        session()->forget([self::SESSION_KEY, self::SHOPPER_SESSION_KEY, self::ENROLMENT_KEY]);
    }

    /**
     * Forget the enrolment session only. A confirmed factor keeps Shopper's
     * session key; clearing that key would sign the staff member out.
     */
    public static function finishEnrolmentAttempt(User $user): void
    {
        session()->forget(self::ENROLMENT_KEY);

        if (! self::hasConfirmedFactor($user)) {
            session()->forget(self::SESSION_KEY);
        }
    }

    /**
     * Serialize enable, confirm, cancel, and recovery-code writes on one user.
     * The confirmed columns are whatever the locked row says when the callback
     * runs; callers must not restore values they read before this transaction.
     * The pending ciphertext is the compare-and-swap token for promotion.
     *
     * @template T
     *
     * @param  Closure(User): T  $callback
     * @return T
     */
    public static function locked(User $user, Closure $callback): mixed
    {
        return DB::transaction(function () use ($user, $callback) {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            event(new StaffTwoFactorRowLocked($locked));
            $locked->refresh();

            return $callback($locked);
        });
    }

    /**
     * A current authenticator code for either confirmed secret, or an unused
     * recovery code of either confirmed factor (consumed on use). A pending
     * store secret is not a confirmed factor; see confirmPendingStoreSecret().
     * Each recovery set is accepted only when its own factor is confirmed.
     */
    public function verify(User $user, string $code): bool
    {
        $code = trim($code);
        $totp = (string) preg_replace('/\s+/', '', $code);

        try {
            if (preg_match('/^\d{6}$/', $totp) === 1) {
                if (filled($user->store_two_factor_secret)
                    && resolve(ShopperTwoFactorProvider::class)->verify(decrypt($user->store_two_factor_secret), $totp)) {
                    return true;
                }

                if (filled($user->two_factor_secret) && filled($user->two_factor_confirmed_at)
                    && resolve(FortifyTwoFactorProvider::class)->verify(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), $totp)) {
                    return true;
                }
            }

            if ($user->consumeStoreRecoveryCode($code)) {
                return true;
            }

            if ($user->consumeFortifyRecoveryCode($code)) {
                return true;
            }
        } catch (Throwable $e) {
            report($e);
        }

        return false;
    }

    /**
     * Promote a pending store secret only when this session started that
     * attempt and the code is a current TOTP for the secret still pending.
     * Recovery codes and any other factor return false. A cancel or a newer
     * enable that commits before the locked write changes the pending
     * ciphertext, and the conditional update then matches nothing.
     */
    public function confirmPendingStoreSecret(User $user, string $code): bool
    {
        $user->refresh();

        if (! self::enrolling($user)) {
            return false;
        }

        $totp = (string) preg_replace('/\s+/', '', trim($code));

        if (preg_match('/^\d{6}$/', $totp) !== 1) {
            return false;
        }

        $verifiedCipher = $user->store_two_factor_pending_secret;

        if (! is_string($verifiedCipher) || $verifiedCipher === '') {
            return false;
        }

        try {
            $valid = resolve(ShopperTwoFactorProvider::class)->verify(decrypt($verifiedCipher), $totp);
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        if ($valid !== true) {
            return false;
        }

        $promoted = self::locked($user, function (User $locked) use ($verifiedCipher): bool {
            if (! self::enrolling($locked)) {
                return false;
            }

            $updated = User::query()
                ->whereKey($locked->getKey())
                ->where('store_two_factor_pending_secret', $verifiedCipher)
                ->update([
                    'store_two_factor_secret' => $verifiedCipher,
                    'store_two_factor_recovery_codes' => $locked->store_two_factor_pending_recovery_codes,
                    'store_two_factor_pending_secret' => null,
                    'store_two_factor_pending_recovery_codes' => null,
                    'updated_at' => now(),
                ]);

            return $updated === 1;
        });

        if ($promoted) {
            $user->refresh();
            TwoFactorAuthenticationEnabled::dispatch($user);
        }

        return $promoted;
    }
}
