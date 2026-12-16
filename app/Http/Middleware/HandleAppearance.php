<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class HandleAppearance
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        View::share('appearance', $request->cookie('appearance') ?? 'light');

        try {
            return $next($request);
        } finally {
            // Reset shared view state so a visitor's theme cookie never leaks
            // to subsequent non-web views or mailables on long-lived Octane workers.
            View::share('appearance', 'light');
        }
    }
}
