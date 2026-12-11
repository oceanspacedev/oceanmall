<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Models\User;
use App\Notifications\EmailChangedNotice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Changing the sign-in email needs the password and warns the old address. */
final class EmailChangeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_web_refuses_a_new_email_without_the_right_password(): void
    {
        $user = User::factory()->create(['email' => 'lama@example.com']);

        foreach ([[], ['current_password' => 'salah-total']] as $password) {
            $this->actingAs($user)
                ->from(route('profile.edit'))
                ->patch(route('profile.update'), [
                    'first_name' => $user->first_name,
                    'last_name' => $user->last_name,
                    'email' => 'baru@example.com',
                    ...$password,
                ])
                ->assertRedirect(route('profile.edit'))
                ->assertSessionHasErrors('current_password');
        }

        $this->assertSame('lama@example.com', $user->fresh()->email);
        Notification::assertNothingSent();
    }

    public function test_web_changes_the_email_with_the_password_and_warns_the_old_address(): void
    {
        $user = User::factory()->create(['email' => 'lama@example.com']);

        $this->actingAs($user)
            ->patch(route('profile.update'), [
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => 'Baru@Example.com ',
                'current_password' => 'password',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $this->assertSame('baru@example.com', $user->fresh()->email);
        $this->assertOldAddressWarned('lama@example.com', 'ba**@example.com');
    }

    public function test_web_saves_a_name_without_the_password(): void
    {
        $user = User::factory()->create(['email' => 'lama@example.com']);

        $this->actingAs($user)
            ->patch(route('profile.update'), [
                'first_name' => 'Sari',
                'last_name' => 'Lestari',
                'email' => 'LAMA@example.com',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('Sari', $user->fresh()->first_name);
        Notification::assertNothingSent();
    }

    public function test_app_refuses_a_new_email_without_the_right_password(): void
    {
        $user = User::factory()->create(['email' => 'lama@example.com']);
        Sanctum::actingAs($user);

        foreach ([[], ['current_password' => 'salah-total']] as $password) {
            $this->patchJson('/api/v1/auth/profile', [
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => 'baru@example.com',
                ...$password,
            ])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        }

        $this->assertSame('lama@example.com', $user->fresh()->email);
        Notification::assertNothingSent();
    }

    public function test_app_changes_the_email_with_the_password_and_warns_the_old_address(): void
    {
        $user = User::factory()->create(['email' => 'lama@example.com']);
        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/auth/profile', [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => 'baru@example.com',
            'current_password' => 'password',
        ])->assertOk()->assertJsonPath('data.email', 'baru@example.com');

        $this->assertOldAddressWarned('lama@example.com', 'ba**@example.com');
    }

    public function test_app_builds_without_the_password_field_still_save_a_name_and_phone(): void
    {
        $user = User::factory()->create(['email' => 'lama@example.com']);
        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/auth/profile', [
            'first_name' => 'Sari',
            'last_name' => 'Lestari',
            'email' => 'lama@example.com',
            'phone_number' => '081234567890',
        ])->assertOk()->assertJsonPath('data.first_name', 'Sari');

        Notification::assertNothingSent();
    }

    private function assertOldAddressWarned(string $oldEmail, string $maskedNewEmail): void
    {
        Notification::assertSentOnDemand(
            EmailChangedNotice::class,
            function (EmailChangedNotice $notice, array $channels, AnonymousNotifiable $notifiable) use ($oldEmail, $maskedNewEmail): bool {
                $mail = $notice->toMail($notifiable);

                return $notifiable->routes['mail'] === $oldEmail
                    && $notice instanceof ShouldQueue
                    && $mail->subject === 'Email akun OceanMall kamu sudah diganti'
                    && str_contains($mail->introLines[0], $maskedNewEmail);
            },
        );
    }
}
