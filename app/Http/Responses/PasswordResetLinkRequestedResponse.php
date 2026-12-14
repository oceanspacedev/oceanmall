<?php

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Http\Responses\FailedPasswordResetLinkRequestResponse as FortifyFailedResponse;

/**
 * One answer to the web "forgot password" form for a registered, an unknown
 * and a throttled e-mail, the same words /api/v1/auth/forgot-password uses:
 * the form must not reveal which e-mails have an account.
 */
final class PasswordResetLinkRequestedResponse implements FailedPasswordResetLinkRequestResponse, SuccessfulPasswordResetLinkRequestResponse
{
    public const MESSAGE = 'Jika email terdaftar, tautan reset kata sandi sudah dikirim.';

    public function __construct(private readonly string $status) {}

    public function toResponse($request)
    {
        if (! in_array($this->status, [Password::RESET_LINK_SENT, Password::INVALID_USER, Password::RESET_THROTTLED], true)) {
            return (new FortifyFailedResponse($this->status))->toResponse($request);
        }

        return $request->wantsJson()
            ? new JsonResponse(['message' => self::MESSAGE])
            : back()->with('status', self::MESSAGE);
    }
}
