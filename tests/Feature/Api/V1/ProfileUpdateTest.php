<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_updating_phone_number_persists_without_revalidating_unchanged_email_dns(): void
    {
        $user = User::factory()->create([
            'email' => 'customer@oceanmall.test',
            'phone_number' => null,
        ]);

        $token = $user->createToken('mobile')->plainTextToken;

        $this->withToken($token)
            ->patchJson('/api/v1/auth/profile', [
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => $user->email,
                'phone_number' => '081234567890',
            ])
            ->assertOk()
            ->assertJsonPath('data.phone_number', '081234567890');

        $this->assertSame('081234567890', $user->fresh()->phone_number);

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.phone_number', '081234567890');
    }

    public function test_changing_email_still_requires_current_password(): void
    {
        $user = User::factory()->create([
            'email' => 'customer@oceanmall.test',
        ]);

        $token = $user->createToken('mobile')->plainTextToken;

        $this->withToken($token)
            ->patchJson('/api/v1/auth/profile', [
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => 'new@example.com',
                'phone_number' => null,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['current_password']);
    }
}
