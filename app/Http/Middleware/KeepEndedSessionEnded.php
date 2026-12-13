<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\SessionLossGuard;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\CookieSessionHandler;
use Illuminate\Session\SessionManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every web request (the web group). A request can run while another tab
 * of the browser signs in or out, and a checkout request can wait seconds
 * on a courier or payment provider. A session the store lost meanwhile
 * (signed in or out in another tab, expired, evicted) is not stored again
 * when the request ends: a cache store (Redis) writes whatever the request
 * saves, a sign-in or a guest session a login ended included (a guest cart
 * is keyed by its session: BrowserSession). Nor does the answer carry a
 * session or XSRF cookie: the browser keeps the one it holds now, which may
 * be a sign-in another tab made meanwhile.
 *
 * Runs before StartSession (bootstrap/app.php priority), so the guard sees
 * the load StartSession makes: a session lost right after it counts as
 * lost, not as a first visit. A cookie session lives only in the browser.
 */
final class KeepEndedSessionEnded
{
    /** Request attribute: the SessionLossGuard of a web request. */
    public const string GUARD = 'checkout.session_loss_guard';

    public function __construct(private readonly SessionManager $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (($this->sessions->getSessionConfig()['driver'] ?? null) === null) {
            return $next($request);
        }

        $store = $this->sessions->driver();
        $handler = $store->getHandler();

        if ($handler instanceof CookieSessionHandler) {
            return $next($request);
        }

        $guard = new SessionLossGuard($handler);
        $store->setHandler($guard);
        $request->attributes->set(self::GUARD, $guard);

        try {
            $response = $next($request);
        } finally {
            $store->setHandler($handler);
        }

        if ($guard->withheld()) {
            foreach ($response->headers->getCookies() as $cookie) {
                if (in_array($cookie->getName(), [$store->getName(), 'XSRF-TOKEN'], true)) {
                    $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
                }
            }
        }

        return $response;
    }
}
