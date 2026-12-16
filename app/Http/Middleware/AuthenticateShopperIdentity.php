<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Shopper\Http\Middleware\Authenticate;

/**
 * Shopper's sign-in check without its own second-factor step. That step signs
 * out a store-secret holder whose session lacks Shopper's marker, which every
 * sign-in removes (the storefront /login included), and it runs before
 * EnsureStaffHasTwoFactor, the one owner of the staff second factor on every
 * Shopper route, could send them to the /cpanel code screen.
 */
final class AuthenticateShopperIdentity extends Authenticate
{
    protected function authenticate($request, array $guards): void
    {
        $guard = (string) config('shopper.auth.guard');

        if (! $this->auth->guard($guard)->check()) {
            $this->unauthenticated($request, $guards);
        }

        $this->auth->shouldUse($guard);
    }
}
