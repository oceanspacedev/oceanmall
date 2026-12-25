<?php

declare(strict_types=1);

use App\Http\Middleware\AuthenticateWebSession;
use App\Http\Middleware\BindCustomerWebCart;
use App\Http\Middleware\EndRevokedSession;
use App\Http\Middleware\EnsureCpanelIsStaffOnly;
use App\Http\Middleware\EnsureEmailIsVerified;
use App\Http\Middleware\EnsureStaffHasTwoFactor;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepEndedSessionEnded;
use App\Http\Middleware\OptionalSanctumAuth;
use App\Http\Middleware\SecurityHeaders;
use App\Support\ProviderBusy;
use Carbon\CarbonInterval;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Session\Middleware\StartSession;
use Inertia\Inertia;
use Sentry\Laravel\Integration;
use Shopper\Http\Middleware\DispatchShopper;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Listeners are registered explicitly (AppServiceProvider and provider
    // modules), so a provider's listeners only exist where it is wired in.
    // Discovery would also register them a second time.
    ->withEvents(discover: false)
    ->withMiddleware(function (Middleware $middleware): void {
        // Trusted proxies come from config/trustedproxy.php (TRUSTED_PROXIES).
        // Reject spoofed Host headers (password-reset links, absolute URLs).
        // Laravel skips this check in the local environment and in tests.
        $middleware->trustHosts();

        $middleware->append(SecurityHeaders::class);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->validateCsrfTokens(except: [
            'webhooks/*',
        ]);

        $middleware->prependToPriorityList(AuthenticatesRequests::class, EndRevokedSession::class);
        // Wraps the session handler before StartSession loads it (web group below).
        $middleware->prependToPriorityList(StartSession::class, KeepEndedSessionEnded::class);
        // Resolve optional Bearer tokens before rate-limiting so authenticated
        // mobile shoppers behind one carrier/office NAT IP get per-user budgets.
        $middleware->prependToPriorityList(ThrottleRequests::class, OptionalSanctumAuth::class);
        // A customer is turned away from /cpanel/* before route binding, so an
        // existing id and a missing one get the same answer: our web-group
        // routes and Shopper's own pages (DispatchShopperForStaffOnly).
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureCpanelIsStaffOnly::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, DispatchShopper::class);

        $middleware->alias([
            'auth.optional' => OptionalSanctumAuth::class,
            'verified' => EnsureEmailIsVerified::class,
        ]);

        $middleware->web(prepend: [
            // A session that ended while the request ran is not stored again
            // (a cache store would), nor handed back to the browser. StartSession
            // itself (App\Http\Middleware\StartSession) never takes up an id
            // the store does not hold.
            KeepEndedSessionEnded::class,
        ], append: [
            // The session of a suspended, anonymized or deleted account ends
            // before `auth`, the cart or Inertia read it (after CSRF).
            EndRevokedSession::class,
            // A password change or reset signs out every other web session
            // (their stored password hash no longer matches).
            AuthenticateWebSession::class,
            // Storefront customers share the web guard; block them from web-group
            // /cpanel/* routes after StartSession has loaded the session user.
            EnsureCpanelIsStaffOnly::class,
            // Staff routes in routes/web.php need the same second factor as Shopper's pages.
            EnsureStaffHasTwoFactor::class,
            HandleAppearance::class,
            // A signed-in customer's session reads the customer's open cart,
            // the one the app shows, before any page or cart action does.
            BindCustomerWebCart::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Provider modules set their own report levels (see app/Integrations/*).

        // What Laravel would log also goes to Sentry, when it has a DSN (config/sentry.php).
        Integration::handles($exceptions);

        // One warning a minute says that calls are refused (ProviderGate), not a stack trace for each.
        $exceptions->dontReportWhen(ProviderBusy::causedBy(...));

        // Laravel's `verified` middleware answers JSON clients with an untranslated sentence.
        $exceptions->map(HttpException::class, static fn (HttpException $e): HttpException => $e->getStatusCode() === 403
            && $e->getMessage() === 'Your email address is not verified.'
                ? new HttpException(403, __($e->getMessage()), $e, $e->getHeaders())
                : $e);

        // A form sent too often: Inertia opens a bare 429 page in a dialog
        // over the form, so its page answers instead.
        $exceptions->render(static function (ThrottleRequestsException $e, Request $request): ?RedirectResponse {
            if (! $request->header('X-Inertia') || $request->isMethod('GET')) {
                return null;
            }

            $seconds = (int) ($e->getHeaders()['Retry-After'] ?? 0);
            $wait = $seconds > 90
                ? CarbonInterval::minutes((int) ceil($seconds / 60))->cascade()->locale('id')->forHumans(['parts' => 2])
                : max(1, $seconds).' detik';
            $message = "Terlalu banyak percobaan. Coba lagi dalam {$wait}.";

            Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

            // Also as an error: a form must not take the answer for a success.
            return back(303)->withErrors(['throttle' => $message]);
        });
    })->create();
