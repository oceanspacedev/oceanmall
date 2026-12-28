<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Http\Responses\PasswordResetLinkRequestedResponse;
use App\Models\User;
use App\Notifications\QueuedResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The web "forgot password" form answers the same for a registered e-mail, an
 * unknown one and a throttled one, as /api/v1/auth/forgot-password already
 * does: the page must not tell a visitor which e-mails have an account (D-L5-7).
 */
final class PasswordResetLinkPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_known_unknown_and_throttled_e_mails_get_the_same_answer(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        foreach ([$user->email, 'nobody-here@example.com', $user->email] as $email) {
            $this->from('/forgot-password')
                ->post('/forgot-password', ['email' => $email])
                ->assertRedirect('/forgot-password')
                ->assertSessionHasNoErrors()
                ->assertSessionHas('status', PasswordResetLinkRequestedResponse::MESSAGE);
        }

        // The link still goes to the real account, once (the repeat is throttled).
        Notification::assertSentToTimes($user, QueuedResetPassword::class, 1);
    }

    /** Sent inside the request, a mail server that is down answered 500 for a registered e-mail only. */
    public function test_the_link_is_sent_by_the_queue_so_a_broken_mail_server_does_not_show(): void
    {
        Queue::fake();
        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors();
        $this->travel(2)->minutes();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();

        Queue::assertPushed(SendQueuedNotifications::class, 2);
        Queue::assertPushed(static fn (SendQueuedNotifications $job): bool => $job->notification instanceof QueuedResetPassword && $job->shouldBeEncrypted);
    }

    public function test_a_link_asked_for_the_old_address_is_not_sent_to_the_new_one(): void
    {
        $user = User::factory()->create();
        $reset = new QueuedResetPassword('token', $user->email);

        $this->assertTrue($reset->shouldSend($user, 'mail'));
        $user->update(['email' => 'pindah@example.com']);
        $this->assertFalse($reset->shouldSend($user, 'mail'));
    }

    public function test_a_link_queued_before_the_address_was_recorded_is_still_sent(): void
    {
        $user = User::factory()->create();
        $older = unserialize('O:37:"App\Notifications\QueuedResetPassword":1:{s:5:"token";s:5:"token";}');

        $this->assertTrue($older->shouldSend($user, 'mail'));
    }

    public function test_a_malformed_e_mail_is_still_a_validation_error(): void
    {
        $this->from('/forgot-password')
            ->post('/forgot-password', ['email' => 'not-an-email'])
            ->assertSessionHasErrors('email');
    }
}
