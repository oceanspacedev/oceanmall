<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires confirmed 2FA for staff accessing /cpanel when enabled
 * (`shopper.auth.require_two_factor`). Account profile, logout, login, and
 * Livewire updates originating from `/cpanel/profile` remain reachable so
 * staff can enable 2FA without a redirect loop.
 */
final class EnsureStaffHasTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('shopper.auth.require_two_factor', false)) {
            return $next($request);
        }

        // Never leave staff locked out of the 2FA setup panel when 2FA is mandatory.
        if (! (bool) config('shopper.auth.2fa_enabled', false)) {
            config()->set('shopper.auth.2fa_enabled', true);
        }

        $isCpanel = $this->isCpanelRequest($request);
        $isLivewireUpdate = $this->isLivewireUpdateRequest($request);

        if (! $isCpanel && ! $isLivewireUpdate) {
            return $next($request);
        }

        $user = $request->user();

        if (! $user instanceof User || ! EnsureCpanelIsStaffOnly::userIsStaff($user)) {
            return $next($request);
        }

        if (filled($user->store_two_factor_secret) || filled($user->two_factor_confirmed_at)) {
            return $next($request);
        }

        if ($isLivewireUpdate) {
            if ($this->livewireUpdateTargetsProtectedCpanelPage($request)) {
                return response()->json([
                    'message' => 'Aktifkan autentikasi dua faktor (2FA) terlebih dahulu sebelum mengelola toko.',
                ], Response::HTTP_FORBIDDEN);
            }

            return $next($request);
        }

        if ($request->routeIs('shopper.profile', 'shopper.logout', 'shopper.login')) {
            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => 'Aktifkan autentikasi dua faktor (2FA) terlebih dahulu sebelum mengelola toko.',
            ], Response::HTTP_FORBIDDEN);
        }

        return redirect()
            ->route('shopper.profile')
            ->with('warning', 'Aktifkan autentikasi dua faktor (2FA) terlebih dahulu sebelum mengelola toko.');
    }

    private function isCpanelRequest(Request $request): bool
    {
        $prefix = trim((string) config('shopper.admin.prefix', 'cpanel'), '/');

        return $prefix !== '' && ($request->is($prefix) || $request->is($prefix.'/*'));
    }

    private function isLivewireUpdateRequest(Request $request): bool
    {
        return $request->routeIs('livewire.*', 'default.livewire.update');
    }

    private function livewireUpdateTargetsProtectedCpanelPage(Request $request): bool
    {
        $prefix = trim((string) config('shopper.admin.prefix', 'cpanel'), '/');

        if ($prefix === '') {
            return false;
        }

        $components = $request->input('components');

        if (! is_array($components)) {
            return false;
        }

        foreach ($components as $component) {
            $snapshotRaw = is_array($component) ? ($component['snapshot'] ?? null) : null;
            $snapshot = is_string($snapshotRaw) ? json_decode($snapshotRaw, true) : $snapshotRaw;

            if (! is_array($snapshot)) {
                continue;
            }

            $path = trim((string) data_get($snapshot, 'memo.path', ''), '/');

            if ($path === '' || ($path !== $prefix && ! str_starts_with($path, $prefix.'/'))) {
                continue;
            }

            if (! in_array($path, [$prefix.'/profile', $prefix.'/login', $prefix.'/logout'], true)) {
                return true;
            }
        }

        return false;
    }
}
