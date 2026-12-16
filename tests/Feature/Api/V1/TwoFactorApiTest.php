<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

final class TwoFactorApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_mobile_two_factor_lifecycle_and_token_revocation(): void
    {
        $user = User::factory()->create();
        $otherToken = $user->createToken('mobile');
        $currentToken = $user->createToken('mobile');

        // Initial status on /auth/me and /auth/two-factor.
        $this->withToken($currentToken->plainTextToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.two_factor_enabled', false)
            ->assertJsonPath('data.two_factor_pending', false);

        $this->withToken($currentToken->plainTextToken)
            ->getJson('/api/v1/auth/two-factor')
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.pending', false)
            ->assertJsonPath('data.recovery_codes_remaining', 0);

        // Wrong password cannot start setup.
        $this->withToken($currentToken->plainTextToken)
            ->postJson('/api/v1/auth/two-factor/enable', ['current_password' => 'wrong-password'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['current_password']);

        // Correct password returns secret + otpauth URL and marks pending.
        $enable = $this->withToken($currentToken->plainTextToken)
            ->postJson('/api/v1/auth/two-factor/enable', ['current_password' => 'password'])
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.pending', true);

        $secret = (string) $enable->json('data.secret');
        $otpauth = (string) $enable->json('data.otpauth_url');
        $this->assertNotSame('', $secret);
        $this->assertStringStartsWith('otpauth://totp/', $otpauth);

        // Wrong OTP fails with 422.
        $this->withToken($currentToken->plainTextToken)
            ->postJson('/api/v1/auth/two-factor/confirm', ['code' => '000000'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        // Valid OTP confirms 2FA, returns recovery codes, keeps current token and revokes other tokens.
        $validOtp = (new Google2FA)->getCurrentOtp($secret);
        $confirm = $this->withToken($currentToken->plainTextToken)
            ->postJson('/api/v1/auth/two-factor/confirm', ['code' => substr($validOtp, 0, 3).' '.substr($validOtp, 3)])
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.pending', false)
            ->assertJsonPath('data.recovery_codes_remaining', 8);

        $codes = $confirm->json('data.recovery_codes');
        $this->assertIsArray($codes);
        $this->assertCount(8, $codes);

        // Other device token was revoked; current token stays valid.
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $otherToken->accessToken->getKey()]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $currentToken->accessToken->getKey()]);

        $this->withToken($currentToken->plainTextToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.two_factor_enabled', true)
            ->assertJsonPath('data.two_factor_pending', false);

        // Login now requires 2FA code.
        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
            'code' => '',
        ])->assertStatus(422)->assertJsonPath('two_factor_required', true);

        // Viewing recovery codes requires current_password.
        $this->withToken($currentToken->plainTextToken)
            ->postJson('/api/v1/auth/two-factor/recovery-codes', ['current_password' => 'wrong'])
            ->assertStatus(422);

        $this->withToken($currentToken->plainTextToken)
            ->postJson('/api/v1/auth/two-factor/recovery-codes', ['current_password' => 'password'])
            ->assertOk()
            ->assertJsonPath('data.recovery_codes', $codes);

        // Regenerating recovery codes replaces them.
        $regen = $this->withToken($currentToken->plainTextToken)
            ->postJson('/api/v1/auth/two-factor/recovery-codes/regenerate', ['current_password' => 'password'])
            ->assertOk();

        $newCodes = $regen->json('data.recovery_codes');
        $this->assertCount(8, $newCodes);
        $this->assertNotSame($codes, $newCodes);

        // Disabling requires current_password.
        $this->withToken($currentToken->plainTextToken)
            ->deleteJson('/api/v1/auth/two-factor', ['current_password' => 'wrong'])
            ->assertStatus(422);

        $this->withToken($currentToken->plainTextToken)
            ->deleteJson('/api/v1/auth/two-factor', ['current_password' => 'password'])
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.pending', false);

        // Login works again without 2FA code.
        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk()->assertJsonStructure(['token']);
    }

    public function test_confirm_rate_limits_wrong_codes_per_account(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('mobile')->plainTextToken;

        $enable = $this->withToken($token)
            ->postJson('/api/v1/auth/two-factor/enable', ['current_password' => 'password'])
            ->assertOk();

        $secret = (string) $enable->json('data.secret');

        foreach (range(1, 5) as $attempt) {
            $this->withToken($token)
                ->postJson('/api/v1/auth/two-factor/confirm', ['code' => '000000'])
                ->assertStatus(422);
        }

        // 6th attempt is blocked even with the valid OTP.
        $this->withToken($token)
            ->postJson('/api/v1/auth/two-factor/confirm', ['code' => (new Google2FA)->getCurrentOtp($secret)])
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }
}
