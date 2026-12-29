<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline browser protections on every response: no framing by other sites
 * (clickjacking of account and /cpanel actions), no content sniffing (uploaded
 * proofs and evidence are served back), and no full URLs in cross-site
 * referrers. A content security policy is only reported in the browser's
 * console, never enforced: it names what the pages load today (Vite chunks,
 * inline Livewire and Inertia scripts, provider pages and images over HTTPS),
 * to tighten from. A response that sets its own value keeps it.
 */
final class SecurityHeaders
{
    private const HEADERS = [
        'X-Frame-Options' => 'SAMEORIGIN',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Content-Security-Policy-Report-Only' => "default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'self'; "
            ."form-action 'self' https:; script-src 'self' 'unsafe-inline' 'unsafe-eval' https:; style-src 'self' 'unsafe-inline' https:; "
            ."img-src 'self' data: blob: https:; font-src 'self' data: https:; connect-src 'self' https: wss:; frame-src 'self' https:; "
            ."worker-src 'self' blob:; manifest-src 'self'",
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        foreach (self::HEADERS as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        // HTTPS only from now on, for a year: the store alone. A browser ignores
        // it over plain HTTP, and a local or staging host never gets it.
        if (app()->isProduction() && ! $response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        // A test host shows the same catalogue: a search engine must not list
        // it beside, or instead of, the store.
        if (! app()->isProduction()) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }
}
