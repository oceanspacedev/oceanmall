<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cpanel;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureCpanelIsStaffOnly;
use App\Models\User;
use App\Support\StaffTwoFactor;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The /cpanel second-factor step for a staff session that has not passed one
 * yet (see EnsureStaffHasTwoFactor). A confirmed factor accepts its
 * authenticator code or a recovery code. A pending store secret is shown and
 * promoted only in the session that started it, and only a current code for
 * that secret makes it the confirmed one.
 */
final class StaffTwoFactorChallengeController extends Controller
{
    /** Wrong codes allowed per account before a pause, as on the API. */
    private const ATTEMPTS = 5;

    private const DECAY_SECONDS = 600;

    public function show(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if (! $user instanceof User || ! StaffTwoFactor::holds($user)) {
            return redirect()->route('shopper.dashboard');
        }

        // A stale pass marker must not skip the challenge when the only store
        // secret left is an unconfirmed attempt.
        if (StaffTwoFactor::passed($user) && StaffTwoFactor::hasConfirmedFactor($user) && ! StaffTwoFactor::enrolling($user)) {
            return redirect()->route('shopper.dashboard');
        }

        $disclosePending = StaffTwoFactor::enrolling($user) && StaffTwoFactor::hasPendingStoreSecret($user);

        return view('cpanel.two-factor-challenge', [
            'qrCode' => $disclosePending ? $user->pendingStoreAuthenticationQrCodeSvg() : null,
            'existingFactor' => StaffTwoFactor::hasConfirmedFactor($user),
            'canCancelOnProfile' => $disclosePending,
            'restartAttempt' => StaffTwoFactor::pendingStoreOnly($user) && ! $disclosePending ? StaffTwoFactor::attemptId($user) : null,
        ]);
    }

    public function restart(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && EnsureCpanelIsStaffOnly::userIsStaff($user), 403);
        $data = $request->validate(['password' => ['required', 'current_password:web'], 'attempt' => ['required', 'string', 'size:64']]);
        StaffTwoFactor::provision($user, restartAttempt: $data['attempt']);

        return redirect()->route('shopper.profile');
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

        $code = (string) $data['code'];
        $confirmedNewSecret = $twoFactor->confirmPendingStoreSecret($user, $code);

        if (! $confirmedNewSecret) {
            $user->refresh();
        }

        $passedExistingFactor = ! $confirmedNewSecret
            && StaffTwoFactor::hasConfirmedFactor($user)
            && $twoFactor->verify($user, $code);

        if (! $confirmedNewSecret && ! $passedExistingFactor) {
            RateLimiter::hit($attempts, self::DECAY_SECONDS);

            return back()->withErrors(['code' => 'Kode verifikasi salah.']);
        }

        RateLimiter::clear($attempts);
        $request->session()->regenerate();
        StaffTwoFactor::markPassed($user);

        if ($confirmedNewSecret) {
            Notification::make()
                ->title(__('shopper::notifications.users_roles.two_factor_enabled'))
                ->success()
                ->send();
        }

        return redirect()->intended(route('shopper.dashboard'));
    }
}
