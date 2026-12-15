<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\CurrentPasswordWithAttemptLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;

final class ProfileController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        $normalizedEmail = User::normalizeEmail((string) $request->input('email', $user->email));
        $request->merge(['email' => $normalizedEmail]);
        $emailChanged = $normalizedEmail !== User::normalizeEmail((string) $user->email);
        // Only run DNS validation when switching to a NEW address; an unchanged address (including
        // local/test accounts or temporary DNS hiccups) must never block name or phone edits.
        $emailRule = $emailChanged && ! app()->runningUnitTests() ? 'email:rfc,dns' : 'email:rfc';
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', $emailRule, 'max:255', static function (string $attribute, mixed $value, \Closure $fail) use ($user, $emailChanged): void {
                if ($emailChanged && is_string($value) && User::emailTaken($value, (int) $user->id)) {
                    $fail('Email sudah dipakai akun lain.');
                }
            }],
            'phone_number' => ['nullable', 'string', 'max:20'],
            // The sign-in email moves the account: a token left on a lost phone must not hand it over.
            ...($emailChanged ? ['current_password' => ['required', 'string', new CurrentPasswordWithAttemptLimit($user)]] : []),
        ]);
        $user->fill(Arr::except($data, 'current_password'));

        if ($emailChanged) {
            $user->email_verified_at = null;
        }

        $user->save();

        if ($emailChanged) {
            $user->sendEmailVerificationNotification();
        }

        return response()->json([
            'data' => $this->payload($user->fresh()),
        ]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => ['required', 'string', 'current_password:sanctum'],
            'password' => ['required', 'string', PasswordRule::default(), 'confirmed'],
        ]);

        $user = $request->user();
        $user->update([
            'password' => $request->password,
        ]);
        // Sign out every other device; keep the session that changed the password.
        $user->tokens()->whereKeyNot($user->currentAccessToken()?->getKey())->delete();

        return response()->json(['message' => 'Kata sandi diperbarui.']);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $user = User::findByEmail((string) $request->input('email'));
        if ($user instanceof User) {
            Password::sendResetLink(['email' => $user->email]);
        }

        return response()->json([
            'message' => 'Jika email terdaftar, tautan reset kata sandi sudah dikirim.',
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', PasswordRule::default(), 'confirmed'],
        ]);

        $status = Password::reset(
            [...$request->only('password', 'password_confirmation', 'token'), 'email' => User::findByEmail((string) $request->input('email'))?->email ?? User::normalizeEmail((string) $request->input('email'))],
            static function (User $user, string $password): void {
                $user->forceFill(['password' => $password])->save();
                $user->tokens()->delete();
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json(['message' => 'Reset kata sandi gagal.'], 422);
        }

        return response()->json(['message' => 'Kata sandi berhasil direset. Masuk lagi di aplikasi.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(User $user): array
    {
        return [
            'id' => $user->id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'phone_number' => $user->phone_number,
            'email_verified_at' => optional($user->email_verified_at)?->toIso8601String(),
            'two_factor_enabled' => $user->hasEnabledTwoFactorAuthentication(),
            'two_factor_pending' => filled($user->two_factor_secret) && ! $user->hasEnabledTwoFactorAuthentication(),
        ];
    }
}
