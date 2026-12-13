<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\WebCart;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binds a signed-in customer's web session to the customer's open cart
 * (WebCart) before the controller, the header badge or any cart action
 * reads the session's cart. Guests' sessions are left as they are.
 */
final class BindCustomerWebCart
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession() && $request->user() !== null) {
            resolve(WebCart::class)->current();
        }

        return $next($request);
    }
}
