<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\StaffTwoFactor;
use Closure;
use Illuminate\Http\Request;
use Shopper\Http\Middleware\Dashboard;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shopper's panel check, except that a staff member who must still set up a
 * second factor opens the profile page before the store is initialized. The
 * factor comes first: EnsureStaffHasTwoFactor keeps the initialization wizard
 * from them until it is set up.
 */
final class ShopperDashboardAfterTwoFactorSetup extends Dashboard
{
    public function handle(Request $request, Closure $next): mixed
    {
        $user = $request->user();

        if ($user instanceof User && $request->routeIs('shopper.profile') && StaffTwoFactor::mustEnrol($user)) {
            abort_unless($user->canAccessDashboard(), Response::HTTP_FORBIDDEN, __('Unauthorized'));

            return $next($request);
        }

        return parent::handle($request, $next);
    }
}
