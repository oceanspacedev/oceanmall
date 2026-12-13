<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Actions\ZoneSessionManager;
use App\Support\WebCart;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binds a signed-in customer's web session to the customer's open cart
 * (WebCart) before the controller, the header badge or any cart action
 * reads the session's cart. Guests' sessions keep the cart they hold.
 *
 * The session then shows the zone and currency that cart is priced in
 * (ZoneSessionManager::followCart()): every page formats the cart's money
 * and the catalogue's prices in the cart's currency, never in a zone the
 * browser selected before the app filled the cart.
 */
final class BindCustomerWebCart
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession()) {
            ZoneSessionManager::followCart(resolve(WebCart::class)->current());
        }

        return $next($request);
    }
}
