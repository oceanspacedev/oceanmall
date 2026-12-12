<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Sent to the address an account used before its e-mail changed, so the
 * owner learns of a takeover. The new address is masked: the old one may
 * already belong to someone else.
 */
final class EmailChangedNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(private readonly string $newEmail)
    {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        [$local, $domain] = explode('@', $this->newEmail, 2) + [1 => ''];

        return (new MailMessage)
            ->subject('Email akun OceanMall kamu sudah diganti')
            ->greeting('Halo,')
            ->line('Email untuk masuk ke akun OceanMall kamu baru saja diganti menjadi '.Str::mask($local, '*', min(2, mb_strlen($local) - 1)).'@'.$domain.'.')
            ->line('Kalau bukan kamu yang menggantinya, segera hubungi kami supaya akunmu bisa kami amankan.')
            ->action('Hubungi kami', route('legal.support'))
            ->line('Kalau memang kamu yang menggantinya, abaikan email ini.');
    }
}
