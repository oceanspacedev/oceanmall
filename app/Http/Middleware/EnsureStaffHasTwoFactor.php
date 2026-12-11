<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\StaffTwoFactor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Second factor for staff on every /cpanel request: Shopper's pages, the staff
 * routes in routes/web.php (web group) and Livewire updates of /cpanel
 * components, decided on the update request itself, where every component's
 * name and page are visible. (Livewire also runs this persistently with a fake
 * request carrying the page's path and route, which cannot tell an update from
 * a page view.)
 *
 * A staff member who holds a second factor must have passed it in this
 * session: the storefront /login and /cpanel/login share the `web` guard and
 * only one of them may have asked. Without one, it is required when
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

    public function handle(Request $request, Closure $next): Response
    {
        $isLivewireUpdate = $this->isLivewireUpdate($request);

        if (! $isLivewireUpdate && ! $this->isCpanelRequest($request)) {
            return $next($request);
        }

        $user = $request->user();

        if (! $user instanceof User || ! EnsureCpanelIsStaffOnly::userIsStaff($user)) {
            return $next($request);
        }

        if ($isLivewireUpdate) {
            return $this->allowsLivewireUpdate($request, $user)
                ? $next($request)
                : response()->json(['message' => self::MESSAGE], Response::HTTP_FORBIDDEN);
        }

        if (StaffTwoFactor::holds($user)) {
            // Pending-only has nothing a previous user-id pass marker can prove.
            // Check it before that marker, on this path as on the Livewire path.
            if (StaffTwoFactor::pendingStoreOnly($user)) {
                if ($request->routeIs('cpanel.two-factor.*', 'shopper.logout')
                    || ($request->routeIs('shopper.profile') && StaffTwoFactor::enrolling($user))) {
                    return $next($request);
                }

                return $this->twoFactorChallenge($request);
            }

            if (StaffTwoFactor::passed($user) || $request->routeIs('cpanel.two-factor.*', 'shopper.logout')) {
                return $next($request);
            }

            // Replacement enrolment cleared the pass marker. This session can
            // still open the profile to cancel; the rest of the panel stays shut.
            if (StaffTwoFactor::enrolling($user) && $request->routeIs('shopper.profile')) {
                return $next($request);
            }

            return $this->twoFactorChallenge($request);
        }

        if (! (bool) config('shopper.auth.require_two_factor', false)) {
            return $next($request);
        }

        if ($request->routeIs('shopper.profile', 'shopper.logout', 'shopper.login')) {
            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => self::MESSAGE], Response::HTTP_FORBIDDEN);
        }

        return redirect()->route('shopper.profile')->with('warning', self::MESSAGE);
    }

    /**
     * Thrown: Livewire ignores a returned response from persistent middleware.
     */
    private function twoFactorChallenge(Request $request): Response
    {
        if ($request->hasHeader('X-Livewire') || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
            abort(Response::HTTP_FORBIDDEN, 'Two-factor verification required.');
        }

        if ($request->isMethod('GET')) {
            $request->session()->put('url.intended', $request->fullUrl());
        }

        return redirect()->route('cpanel.two-factor.show');
    }

    private function isCpanelRequest(Request $request): bool
    {
        $prefix = trim((string) config('shopper.admin.prefix', 'cpanel'), '/');

        return $request->is($prefix, $prefix.'/*');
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

        if (StaffTwoFactor::pendingStoreOnly($user)) {
            return StaffTwoFactor::enrolling($user) && array_diff($components, self::SETUP_COMPONENTS) === [];
        }

        if (StaffTwoFactor::hasConfirmedFactor($user) && StaffTwoFactor::passed($user)) {
            return true;
        }

        // Same setup boundary as a first enrolment: the session that started a
        // replacement may cancel it, and may not open the rest of the panel.
        if (StaffTwoFactor::holds($user) && StaffTwoFactor::enrolling($user)) {
            return array_diff($components, self::SETUP_COMPONENTS) === [];
        }

        if (StaffTwoFactor::holds($user)) {
            return StaffTwoFactor::passed($user);
        }

        if (! (bool) config('shopper.auth.require_two_factor', false)) {
            return true;
        }

        return array_diff($components, self::SETUP_COMPONENTS) === [];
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
