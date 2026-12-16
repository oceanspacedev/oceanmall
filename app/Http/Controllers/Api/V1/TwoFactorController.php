<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\CurrentPasswordWithAttemptLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Fortify;

final class TwoFactorController extends Controller
{
    private const int CONFIRM_ATTEMPTS = 5;

    private const int CONFIRM_DECAY_SECONDS = 600;

    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'data' => $this->statusPayload($user),
        ]);
    }

    public function enable(Request $request, EnableTwoFactorAuthentication $enable): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $request->validate([
            'current_password' => ['required', 'string', new CurrentPasswordWithAttemptLimit($user)],
        ]);

        if ($user->hasEnabledTwoFactorAuthentication()) {
            return response()->json([
                'message' => 'Verifikasi dua langkah sudah aktif.',
            ], 422);
        }

        // Force a fresh secret when restarting an unconfirmed setup so an abandoned secret is replaced.
        $enable($user, force: true);
        $user->refresh();

        $secret = Fortify::currentEncrypter()->decrypt((string) $user->two_factor_secret);

        return response()->json([
            'message' => 'Pindai kode QR atau salin kunci ke aplikasi autentikator, lalu masukkan kode 6 digit.',
            'data' => [
                ...$this->statusPayload($user),
                'secret' => $secret,
                'otpauth_url' => $user->twoFactorQrCodeUrl(),
            ],
        ]);
    }

    public function confirm(Request $request, ConfirmTwoFactorAuthentication $confirm): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $data = $request->validate([
            'code' => ['required', 'string', 'max:32'],
        ]);

        if ($user->hasEnabledTwoFactorAuthentication()) {
            return response()->json([
                'message' => 'Verifikasi dua langkah sudah aktif.',
            ], 422);
        }

        if (empty($user->two_factor_secret)) {
            return response()->json([
                'message' => 'Mulai pengaturan verifikasi dua langkah terlebih dahulu.',
            ], 422);
        }

        $attemptsKey = 'api-two-factor-confirm:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($attemptsKey, self::CONFIRM_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($attemptsKey);

            return response()->json([
                'message' => 'Terlalu banyak percobaan kode. Coba lagi dalam '.max(1, (int) ceil($seconds / 60)).' menit.',
            ], 429)->header('Retry-After', (string) $seconds);
        }

        $code = (string) preg_replace('/\s+/', '', trim($data['code']));

        try {
            $confirm($user, $code);
        } catch (ValidationException) {
            RateLimiter::hit($attemptsKey, self::CONFIRM_DECAY_SECONDS);

            return response()->json([
                'message' => 'Kode verifikasi tidak valid. Pastikan kode 6 digit sesuai aplikasi autentikator.',
                'errors' => [
                    'code' => ['Kode verifikasi tidak valid.'],
                ],
            ], 422);
        }

        RateLimiter::clear($attemptsKey);
        $user->refresh();

        return response()->json([
            'message' => 'Verifikasi dua langkah berhasil diaktifkan.',
            'data' => [
                ...$this->statusPayload($user),
                'recovery_codes' => $this->recoveryCodesList($user),
            ],
        ]);
    }

    public function recoveryCodes(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $request->validate([
            'current_password' => ['required', 'string', new CurrentPasswordWithAttemptLimit($user)],
        ]);

        if (! $user->hasEnabledTwoFactorAuthentication()) {
            return response()->json([
                'message' => 'Verifikasi dua langkah belum aktif.',
            ], 422);
        }

        return response()->json([
            'data' => [
                'recovery_codes' => $this->recoveryCodesList($user),
            ],
        ]);
    }

    public function regenerateRecoveryCodes(Request $request, GenerateNewRecoveryCodes $generate): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $request->validate([
            'current_password' => ['required', 'string', new CurrentPasswordWithAttemptLimit($user)],
        ]);

        if (! $user->hasEnabledTwoFactorAuthentication()) {
            return response()->json([
                'message' => 'Verifikasi dua langkah belum aktif.',
            ], 422);
        }

        $generate($user);
        $user->refresh();

        return response()->json([
            'message' => 'Kode pemulihan baru berhasil dibuat. Kode lama tidak berlaku lagi.',
            'data' => [
                'recovery_codes' => $this->recoveryCodesList($user),
            ],
        ]);
    }

    public function disable(Request $request, DisableTwoFactorAuthentication $disable): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $request->validate([
            'current_password' => ['required', 'string', new CurrentPasswordWithAttemptLimit($user)],
        ]);

        if (empty($user->two_factor_secret)) {
            return response()->json([
                'message' => 'Verifikasi dua langkah memang belum aktif.',
                'data' => $this->statusPayload($user),
            ]);
        }

        $wasEnabled = $user->hasEnabledTwoFactorAuthentication();
        $disable($user);
        $user->refresh();

        return response()->json([
            'message' => $wasEnabled
                ? 'Verifikasi dua langkah dinonaktifkan.'
                : 'Pengaturan verifikasi dua langkah dibatalkan.',
            'data' => $this->statusPayload($user),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function statusPayload(User $user): array
    {
        $enabled = $user->hasEnabledTwoFactorAuthentication();
        $pending = filled($user->two_factor_secret) && ! $enabled;

        return [
            'enabled' => $enabled,
            'pending' => $pending,
            'confirmed_at' => optional($user->two_factor_confirmed_at)?->toIso8601String(),
            'recovery_codes_remaining' => $enabled ? count($this->recoveryCodesList($user)) : 0,
        ];
    }

    /**
     * @return list<string>
     */
    private function recoveryCodesList(User $user): array
    {
        if (empty($user->two_factor_recovery_codes)) {
            return [];
        }

        return array_values(array_filter(
            $user->recoveryCodes(),
            static fn (mixed $code): bool => is_string($code) && $code !== '',
        ));
    }
}
