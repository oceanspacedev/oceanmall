<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Shopper\Cart\Models\Cart;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends a web session that names an account which no longer signs in
 * (suspended, anonymized or deleted: the user provider returns nobody),
 * before anything reads the session. It still holds that account's cart,
 * checkout address and pending two-step login, and the cart pages trust the
 * session alone. A guest session that holds a customer's cart is ended too:
 * a sign-out that kept the session left it there, as a refused /cpanel login
 * did before RefusePanelLoginEarly. The browser continues with a fresh guest
 * session and loses its remember-me cookie. Runs ahead of `auth` (bootstrap/app.php).
 */
final class EndRevokedSession
{
    /** Fortify keeps the account of a pending two-factor challenge here. */
    private const PENDING_LOGIN = 'login.id';

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');

        if ($guard instanceof SessionGuard && $request->hasSession()
            && ($this->namesRevokedAccount($request, $guard) || $this->guestHoldsCustomerCart($request))) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Cookie::queue(Cookie::forget($guard->getRecallerName()));
        }

        return $next($request);
    }

    private function namesRevokedAccount(Request $request, SessionGuard $guard): bool
    {
        $pending = $request->session()->get(self::PENDING_LOGIN);

        if ($pending !== null && $guard->getProvider()->retrieveById($pending) === null) {
            return true;
        }

        $named = $request->session()->has($guard->getName()) || $request->cookies->has($guard->getRecallerName());

        return $named && $guard->user() === null;
    }

    /** Nobody is signed in, as the cart pages see it (`auth()`), yet the session holds a customer's cart. */
    private function guestHoldsCustomerCart(Request $request): bool
    {
        $cart = $request->session()->get((string) config('shopper.cart.session.key', 'shopper_cart'));

        return $cart !== null && Auth::guest() && Cart::query()->whereKey($cart)->whereNotNull('customer_id')->exists();
    }
}
