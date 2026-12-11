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
 * routes in routes/web.php (web group) and Livewire updates (persistent).
 *
 * A staff member who holds a second factor must have passed it in this
 * session: the storefront /login and /cpanel/login share the `web` guard and
 * only one of them may have asked. Without one, it is required when
 * `shopper.auth.require_two_factor` is on: Livewire update endpoints and
 * account / logout routes stay reachable so staff can set it up.
 */
final class EnsureStaffHasTwoFactor
{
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

        if ($request->routeIs('shopper.profile', 'shopper.logout', 'shopper.login', 'livewire.*')
            || $request->hasHeader('X-Livewire')) {
            return $next($request);
        }

        return redirect()
            ->route('shopper.profile')
            ->with('warning', 'Aktifkan autentikasi dua faktor (2FA) terlebih dahulu sebelum mengelola toko.');
    }

    private function isCpanelRequest(Request $request): bool
    {
        $prefix = trim((string) config('shopper.admin.prefix', 'cpanel'), '/');

        return $request->is($prefix, $prefix.'/*');
    }
}
