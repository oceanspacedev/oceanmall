<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified as BaseEnsureEmailIsVerified;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\Request;

/**
 * Laravel's `verified` middleware answers JSON with a fixed English message,
 * which the app shows to the buyer. This one answers in the app's language.
 */
final class EnsureEmailIsVerified extends BaseEnsureEmailIsVerified
{
    /**
     * @param  Request  $request
     */
    public function handle($request, Closure $next, $redirectToRoute = null)
    {
        $user = $request->user();

        if ($request->expectsJson() && (! $user || ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()))) {
            abort(403, __('Your email address is not verified.'));
        }

        return parent::handle($request, $next, $redirectToRoute);
    }
}
