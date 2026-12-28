<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * The password reset e-mail, sent by the queue: "forgot password" gives the
 * same answer, as fast, for a known and an unknown address, also while the
 * mail transport is down. Encrypted: the job carries the reset token.
 */
final class QueuedResetPassword extends ResetPassword implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** The address the token was asked for; null in a job queued before it was recorded. */
    private ?string $email = null;

    public function __construct(#[\SensitiveParameter] string $token, string $email)
    {
        parent::__construct($token);
        $this->email = $email;
        $this->afterCommit();
    }

    /** The account changed its address meanwhile: the token is not the new mailbox's. */
    public function shouldSend(CanResetPassword $notifiable, string $channel): bool
    {
        return $this->email === null || $notifiable->getEmailForPasswordReset() === $this->email;
    }
}
