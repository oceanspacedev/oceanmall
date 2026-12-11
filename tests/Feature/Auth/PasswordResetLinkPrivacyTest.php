<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Http\Responses\PasswordResetLinkRequestedResponse;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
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
        Notification::assertSentToTimes($user, ResetPassword::class, 1);
    }

    public function test_a_malformed_e_mail_is_still_a_validation_error(): void
    {
        $this->from('/forgot-password')
            ->post('/forgot-password', ['email' => 'not-an-email'])
            ->assertSessionHasErrors('email');
    }
}
