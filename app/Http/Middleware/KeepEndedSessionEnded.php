<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\CheckoutSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A checkout request can wait seconds on a courier or payment provider. A
 * session the store lost meanwhile (signed out in another tab, expired)
 * is not stored again when the request ends: a cache store (Redis) writes
 * whatever the request saves, sign-in included. The browser gets a new,
 * empty session instead.
 */
final class KeepEndedSessionEnded
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        CheckoutSession::noteStored();

        $response = $next($request);

        if (CheckoutSession::ended()) {
            $request->session()->invalidate();
        }

        return $response;
    }
}
