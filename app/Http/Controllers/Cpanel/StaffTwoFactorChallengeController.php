<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cpanel;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\StaffTwoFactor;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The /cpanel second-factor step for a staff session that has not passed one
 * yet (see EnsureStaffHasTwoFactor). Accepts the code of either secret the
 * account holds, or one of its recovery codes; while a new store secret is
 * being set up, only a code from that secret (StaffTwoFactor::verify).
 */
final class StaffTwoFactorChallengeController extends Controller
{
    /** Wrong codes allowed per account before a pause, as on the API. */
    private const ATTEMPTS = 5;

    private const DECAY_SECONDS = 600;

    public function show(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if (! $user instanceof User || ! StaffTwoFactor::holds($user) || StaffTwoFactor::passed($user)) {
            return redirect()->route('shopper.dashboard');
        }

        $qrCode = StaffTwoFactor::enrolling($user) ? $user->getStoreAuthenticationQrCodeSvg() : null;

        return view('cpanel.two-factor-challenge', ['qrCode' => $qrCode]);
    }

    public function store(Request $request, StaffTwoFactor $twoFactor): RedirectResponse
    {
        $user = $request->user();

        if (! $user instanceof User || ! StaffTwoFactor::holds($user)) {
            return redirect()->route('shopper.dashboard');
        }

        $data = $request->validate(['code' => ['required', 'string', 'max:64']]);
        $attempts = 'cpanel-two-factor:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($attempts, self::ATTEMPTS)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($attempts) / 60));

            return back()->withErrors(['code' => "Terlalu banyak percobaan kode. Coba lagi dalam {$minutes} menit."]);
        }

        if (! $twoFactor->verify($user, (string) $data['code'])) {
            RateLimiter::hit($attempts, self::DECAY_SECONDS);

            return back()->withErrors(['code' => 'Kode verifikasi salah.']);
        }

        RateLimiter::clear($attempts);
        $request->session()->regenerate();
        StaffTwoFactor::markPassed($user);

        return redirect()->intended(route('shopper.dashboard'));
    }
}
