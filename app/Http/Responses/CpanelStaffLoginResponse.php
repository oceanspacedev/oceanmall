<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Http\Middleware\EnsureCpanelIsStaffOnly;
use App\Models\User;
use App\Support\StaffTwoFactor;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Shopper\Contracts\LoginResponse as LoginResponseContract;
use Shopper\Facades\Shopper;

final class CpanelStaffLoginResponse implements LoginResponseContract
{
    /**
     * Shopper's Login component calls `Shopper::auth()->login($user)` and then
     * resolves `app(LoginResponse::class)` inside Livewire's action call. Validating
     * here ensures a ValidationException is caught by Livewire's SupportValidation
     * hook instead of escaping toResponse() after SupportValidation exits (which
     * crashes Laravel's Handler::invalid() on Livewire's Redirector::withInput).
     */
    public function __construct()
    {
        if (Shopper::auth()->user() !== null) {
            self::ensureStaffAllowed();
            self::recordStoreCodeChallenge();
        }
    }

    /**
     * @param  Request  $request
     */
    public function toResponse($request): mixed
    {
        self::ensureStaffAllowed();

        $prefix = '/'.trim((string) config('shopper.admin.prefix', 'cpanel'), '/');
        $intended = $request->hasSession()
            ? $request->session()->pull('url.intended')
            : session()->pull('url.intended');
        $intendedPath = is_string($intended) ? (string) parse_url($intended, PHP_URL_PATH) : '';

        if (is_string($intended) && ($intendedPath === $prefix || str_starts_with($intendedPath, $prefix.'/'))) {
            return redirect()->to($intended);
        }

        return redirect()->to(route('shopper.dashboard'));
    }

    /**
     * Shopper's Login reaches this response for a store-secret holder only
     * after its own code challenge (Login::shouldChallenge, the same condition),
     * so /cpanel does not ask for a second code (EnsureStaffHasTwoFactor).
     */
    private static function recordStoreCodeChallenge(): void
    {
        $user = Shopper::auth()->user();

        if ($user instanceof User && config('shopper.auth.2fa_enabled') && filled($user->store_two_factor_secret)) {
            StaffTwoFactor::markPassed($user);
        }
    }

    /**
     * Why the panel turns this account away, or null when it signs in.
     * RefusePanelLoginEarly asks before Shopper signs the account in; the
     * check here backs it up. An anonymized account belongs to no one: it
     * fails like a wrong password, even while also suspended.
     */
    public static function refusal(mixed $user): ?string
    {
        return match (true) {
            $user instanceof User && $user->isAnonymized() => __('shopper::pages/auth.login.failed'),
            $user instanceof User && $user->isSuspended() => __('Your staff account has been suspended.'),
            ! EnsureCpanelIsStaffOnly::userIsStaff($user) => __('This account cannot access the store operations panel.'),
            default => null,
        };
    }

    private static function ensureStaffAllowed(): void
    {
        $refusal = self::refusal(Shopper::auth()->user());

        if ($refusal !== null) {
            Shopper::auth()->logout();

            throw ValidationException::withMessages(['data.email' => $refusal]);
        }
    }
}
