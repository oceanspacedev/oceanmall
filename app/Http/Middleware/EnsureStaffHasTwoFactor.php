<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\StaffTwoFactor;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Second factor for staff on every /cpanel request except Shopper's static
 * assets: Shopper's pages (through DispatchShopperForStaffOnly, which every
 * Shopper route runs), the staff routes in routes/web.php (web group) and
 * Livewire updates of /cpanel components, decided on the update request
 * itself, where every component's name and page are visible. (Livewire also
 * runs this persistently with a fake request carrying the page's path and
 * route, which cannot tell an update from a page view.)
 *
 * A staff member who holds a second factor must have passed it in this
 * session: the storefront /login and /cpanel/login share the `web` guard and
 * only one of them may have asked. The same holds for Fortify's routes that
 * create, replace, confirm or read a factor: they ask only for the password, so
 * a session that has not passed could otherwise enrol a factor of its own and
 * use it on the challenge; the storefront security page sends it to the code
 * screen, since Fortify's state check there deletes an unconfirmed secret.
 * Without one, it is required when
 * `shopper.auth.require_two_factor` is on, and until then staff reach only the
 * profile page and their own account components, to set it up.
 */
final class EnsureStaffHasTwoFactor
{
    private const MESSAGE = 'Aktifkan autentikasi dua faktor (2FA) terlebih dahulu sebelum mengelola toko.';

    /**
     * Livewire components a staff member without a second factor may update:
     * the profile page's own account components and the panel chrome. Any other
     * component, such as a slide-over opened from the profile page, is refused.
     */
    private const SETUP_COMPONENTS = [
        'shopper-account-index',
        'shopper-account.profile',
        'shopper-account.password',
        'shopper-account.two-factor',
        'shopper-account.devices',
        'shopper-account.dropdown',
        'shopper-locale-switcher',
        'notifications',
        'sidebar',
    ];

    /**
     * What a session that has just saved a secret, and not yet entered a code
     * from it, may update: the toast that says so. Refused, Livewire covers the
     * QR code and the recovery codes with the refusal.
     */
    private const ENROLLING_COMPONENTS = ['notifications'];

    /** Fortify's factor management routes (not its sign-in challenge). */
    private const FACTOR_ROUTES = [
        'two-factor.enable',
        'two-factor.confirm',
        'two-factor.disable',
        'two-factor.qr-code',
        'two-factor.secret-key',
        'two-factor.recovery-codes',
        'two-factor.regenerate-recovery-codes',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $isLivewireUpdate = $this->isLivewireUpdate($request);
        $managesFactor = $request->routeIs(self::FACTOR_ROUTES);
        $isFactorPage = $request->routeIs('security.edit');

        if (! $isLivewireUpdate && ! $managesFactor && ! $isFactorPage && ! $this->isCpanelRequest($request)) {
            return $next($request);
        }

        $user = $request->user();

        if (! $user instanceof User || ! EnsureCpanelIsStaffOnly::userIsStaff($user)) {
            return $next($request);
        }

        if ($managesFactor) {
            abort_if(StaffTwoFactor::holds($user) && ! StaffTwoFactor::passed($user), Response::HTTP_FORBIDDEN, 'Two-factor verification required.');

            return $next($request);
        }

        if ($isLivewireUpdate) {
            return $this->allowsLivewireUpdate($request, $user)
                ? $next($request)
                : response()->json(['message' => self::MESSAGE], Response::HTTP_FORBIDDEN);
        }

        if (StaffTwoFactor::holds($user)) {
            if (StaffTwoFactor::passed($user) || $request->routeIs('cpanel.two-factor.*', 'shopper.logout')) {
                return $next($request);
            }

            // Livewire's repeat of this check, with the page's route in place of
            // the update's: what decides is the update the browser sent.
            if ($request !== request() && $this->isLivewireUpdate(request()) && $this->updatesOnlyTheEnrolmentToast(request(), $user)) {
                return $next($request);
            }

            // Thrown: Livewire ignores a returned response from persistent middleware.
            if ($request->hasHeader('X-Livewire') || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
                abort(Response::HTTP_FORBIDDEN, 'Two-factor verification required.');
            }

            if ($request->isMethod('GET')) {
                $request->session()->put('url.intended', $request->fullUrl());
            }

            return Inertia::location(route('cpanel.two-factor.show'));
        }

        if ($isFactorPage || ! StaffTwoFactor::mustEnrol($user)) {
            return $next($request);
        }

        // Shopper sends a refusal to forbidden; refusing it here would bounce
        // between it and profile. The profile page opens before the store is
        // initialized (ShopperDashboardAfterTwoFactorSetup), so the wizard waits.
        if ($request->routeIs('shopper.profile', 'shopper.logout', 'shopper.login', 'shopper.forbidden')) {
            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => self::MESSAGE], Response::HTTP_FORBIDDEN);
        }

        return redirect()->route('shopper.profile')->with('warning', self::MESSAGE);
    }

    private function isCpanelRequest(Request $request): bool
    {
        $prefix = trim((string) config('shopper.admin.prefix', 'cpanel'), '/');

        return $request->is($prefix, $prefix.'/*') && ! $request->routeIs('shopper.asset');
    }

    /**
     * The Livewire update endpoint itself. A header alone is not enough: anyone
     * can send X-Livewire with a page request.
     */
    private function isLivewireUpdate(Request $request): bool
    {
        return $request->routeIs('livewire.*', 'default.livewire.update');
    }

    private function allowsLivewireUpdate(Request $request, User $user): bool
    {
        $components = $this->cpanelComponentNames($request);

        if ($components === []) {
            return true;
        }

        if (StaffTwoFactor::holds($user)) {
            return StaffTwoFactor::passed($user) || $this->updatesOnlyTheEnrolmentToast($request, $user);
        }

        return ! StaffTwoFactor::mustEnrol($user) || array_diff($components, self::SETUP_COMPONENTS) === [];
    }

    private function updatesOnlyTheEnrolmentToast(Request $update, User $user): bool
    {
        $components = $this->cpanelComponentNames($update);

        return $components !== []
            && array_diff($components, self::ENROLLING_COMPONENTS) === []
            && StaffTwoFactor::enrolling($user);
    }

    /**
     * Names of the update's components that live on a /cpanel page. Livewire
     * checks each snapshot's checksum, memo included, before it runs anything,
     * and refuses a snapshot it cannot read.
     *
     * @return list<string>
     */
    private function cpanelComponentNames(Request $request): array
    {
        $prefix = trim((string) config('shopper.admin.prefix', 'cpanel'), '/');
        $components = $request->input('components');
        $names = [];

        foreach (is_array($components) ? $components : [] as $component) {
            $snapshot = is_array($component) ? ($component['snapshot'] ?? null) : null;
            $snapshot = is_string($snapshot) ? json_decode($snapshot, true) : $snapshot;
            $path = trim((string) data_get($snapshot, 'memo.path', ''), '/');

            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                $names[] = (string) data_get($snapshot, 'memo.name', '');
            }
        }

        return $names;
    }
}
