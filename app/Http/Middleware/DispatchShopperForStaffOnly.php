<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Shopper\Http\Middleware\DispatchShopper;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs inside Shopper's cpanel middleware stack AFTER StartSession and
 * AuthenticateSession, and is registered as persistent middleware on Livewire
 * updates. Storefront customers share the web guard, so an authenticated
 * shopper (or a demoted staff member on an open Livewire tab) is blocked here
 * with a real started session.
 *
 * Every Shopper route runs it, including the pages Shopper registers outside
 * its configurable group (forbidden, initialize, sign-in), so the staff
 * second factor is checked here too.
 */
final class DispatchShopperForStaffOnly extends DispatchShopper
{
    public function handle(Request $request, Closure $next): mixed
    {
        $user = $request->user();

        if ($user !== null && ! EnsureCpanelIsStaffOnly::userIsStaff($user)) {
            // Thrown, not returned: Livewire runs persistent middleware on its
            // update endpoint and ignores any answer that is not a redirect, so
            // a returned 403 would let the component update go through.
            if (($request->expectsJson() && ! $request->header('X-Inertia')) || $request->hasHeader('X-Livewire')) {
                abort(Response::HTTP_FORBIDDEN, 'Unauthorized');
            }

            return redirect()->route('dashboard');
        }

        return resolve(EnsureStaffHasTwoFactor::class)
            ->handle($request, fn (Request $request): mixed => parent::handle($request, $next));
    }
}
