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
 * routes in routes/web.php (web group) and Livewire updates (persistent: Livewire
 * runs it again with the path of the page each component lives on).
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
        if (! $this->isCpanelRequest($request)) {
            return $next($request);
        }

        $user = $request->user();

        if (! $user instanceof User || ! EnsureCpanelIsStaffOnly::userIsStaff($user)) {
            return $next($request);
        }

        if (StaffTwoFactor::holds($user)) {
            if (StaffTwoFactor::passed($user) || $request->routeIs('cpanel.two-factor.*', 'shopper.logout')) {
                return $next($request);
            }

            // Thrown: Livewire ignores a returned response from persistent middleware.
            if ($request->hasHeader('X-Livewire') || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
                abort(Response::HTTP_FORBIDDEN, 'Two-factor verification required.');
            }

            if ($request->isMethod('GET')) {
                $request->session()->put('url.intended', $request->fullUrl());
            }

            return redirect()->route('cpanel.two-factor.show');
        }

        if (! (bool) config('shopper.auth.require_two_factor', false)) {
            return $next($request);
        }

        if ($this->isLivewireUpdate($request)) {
            abort_unless($this->onlySetupComponents($request), Response::HTTP_FORBIDDEN, self::MESSAGE);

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

    private function isCpanelRequest(Request $request): bool
    {
        $prefix = trim((string) config('shopper.admin.prefix', 'cpanel'), '/');

        return $request->is($prefix, $prefix.'/*');
    }

    /**
     * The Livewire update endpoint, seen here through the persistent pass (its
     * path is the page's, its route the endpoint's). A header alone is not
     * enough: anyone can send X-Livewire with a page request.
     */
    private function isLivewireUpdate(Request $request): bool
    {
        return $request->routeIs('livewire.*', 'default.livewire.update');
    }

    /**
     * Every component in the update is one of SETUP_COMPONENTS. Livewire checks
     * each snapshot's checksum, memo.name included, before it runs anything.
     */
    private function onlySetupComponents(Request $request): bool
    {
        $components = $request->input('components');

        if (! is_array($components) || $components === []) {
            return false;
        }

        foreach ($components as $component) {
            $snapshot = is_array($component) ? ($component['snapshot'] ?? null) : null;
            $snapshot = is_string($snapshot) ? json_decode($snapshot, true) : $snapshot;
            $name = is_array($snapshot) ? data_get($snapshot, 'memo.name') : null;

            if (! is_string($name) || ! in_array($name, self::SETUP_COMPONENTS, true)) {
                return false;
            }
        }

        return true;
    }
}
