<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class UnverifiedEmailMessageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_app_is_told_in_indonesian_to_verify_the_email(): void
    {
        Sanctum::actingAs(User::factory()->unverified()->create());

        $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => 1])
            ->assertForbidden()
            ->assertJsonPath('message', 'Verifikasi alamat emailmu terlebih dahulu sebelum melanjutkan.');
    }

    public function test_the_web_still_sends_an_unverified_buyer_to_the_verification_page(): void
    {
        $this->actingAs(User::factory()->unverified()->create())
            ->get(route('account.orders'))
            ->assertRedirect(route('verification.notice'));
    }
}
