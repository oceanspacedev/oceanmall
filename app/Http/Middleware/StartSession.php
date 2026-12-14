<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\SessionLossGuard;
use Illuminate\Http\Request;
use Illuminate\Session\CookieSessionHandler;
use Illuminate\Session\Middleware\StartSession as LaravelStartSession;

/**
 * Laravel's StartSession, except that it never takes up a session id the
 * store does not hold. Laravel keeps any well-formed id a session cookie
 * names and the store then writes the session under it: an expired session
 * comes back (the database store updates the row it read, a cache store
 * puts it again), and so does one that was garbage collected or evicted. A
 * web guest's cart is keyed by its session id (CartOwner::sessionKey(),
 * BrowserSession), so a retained cookie of an expired guest session named
 * that guest's cart again, for whoever used the browser next.
 *
 * Once the session is loaded: when the browser sent an id the store held no
 * session for, the session gets a new id. The store only ever writes
 * sessions it issued and still held, so an id it ended never names
 * anything again.
 *
 * Bound in place of Laravel's (AppServiceProvider::register()), so every
 * route that starts a session gets it: the web group, Shopper's /cpanel
 * routes (their own middleware list) and Livewire. A cookie session lives
 * in the browser and is left as Laravel starts it.
 */
final class StartSession extends LaravelStartSession
{
    protected function startSession(Request $request, $session)
    {
        $handler = $session->getHandler();

        if ($handler instanceof CookieSessionHandler) {
            return parent::startSession($request, $session);
        }

        // The load, seen through a SessionLossGuard: KeepEndedSessionEnded's
        // on web routes, else one for this load only.
        $load = $handler instanceof SessionLossGuard ? $handler : new SessionLossGuard($handler);
        $session->setHandler($load);

        try {
            parent::startSession($request, $session);
        } finally {
            $session->setHandler($handler);
        }

        if ($load->loadedId() === null && $request->cookies->get($session->getName()) === $session->getId()) {
            $session->migrate();
        }

        return $session;
    }
}
