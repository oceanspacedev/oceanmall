<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\User;
use App\Notifications\QueuedVerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Email verification proves the address for notifications; it never gates a
 * customer from buying, paying or managing orders (web and app). Staff
 * warehouse routes under /cpanel still require it.
 */
final class UnverifiedEmailMessageTest extends TestCase
{
    use RefreshDatabase;

    private function verifiedOnlyRoute(): string
    {
        // Stands in for the staff routes that keep `verified` (routes/web.php, /cpanel).
        Route::middleware(['web', 'auth', 'verified'])->get('/__verified-only', static fn (): string => 'ok');

        return '/__verified-only';
    }

    public function test_the_verified_middleware_still_answers_in_indonesian_when_the_email_is_not_verified(): void
    {
        $this->actingAs(User::factory()->unverified()->create())
            ->getJson($this->verifiedOnlyRoute())
            ->assertForbidden()
            ->assertJsonPath('message', 'Verifikasi alamat emailmu terlebih dahulu sebelum melanjutkan.');
    }

    public function test_the_verified_middleware_still_sends_an_unverified_user_to_the_verification_page(): void
    {
        $this->actingAs(User::factory()->unverified()->create())
            ->get($this->verifiedOnlyRoute())
            ->assertRedirect(route('verification.notice'));
    }

    public function test_an_unverified_customer_is_not_locked_out_of_the_web_account(): void
    {
        $this->actingAs(User::factory()->unverified()->create());

        foreach (['dashboard', 'account.orders', 'account.addresses', 'account.notifications'] as $name) {
            $this->get(route($name))->assertOk();
        }

        $checkout = $this->get(route('shop.checkout.index'));
        $this->assertNotSame(route('verification.notice'), $checkout->headers->get('Location'));

        $security = $this->get(route('security.edit'));
        $this->assertNotSame(route('verification.notice'), $security->headers->get('Location'));
    }

    public function test_a_new_web_registration_can_use_the_account_at_once_and_still_gets_the_verification_mail(): void
    {
        Notification::fake();

        $this->post(route('register.store'), [
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
            'email' => 'budi-baru@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));

        $user = User::findByEmail('budi-baru@example.com');
        $this->assertNotNull($user);
        $this->assertNull($user->email_verified_at);

        $this->get(route('dashboard'))->assertOk();

        Notification::assertSentTo($user, QueuedVerifyEmail::class);
    }

    public function test_an_unverified_app_customer_is_not_blocked_from_ordering_or_order_actions(): void
    {
        Sanctum::actingAs(User::factory()->unverified()->create());

        $placeOrder = $this->postJson('/api/v1/checkout/place-order', ['payment_method_id' => 1]);
        $this->assertNotSame(403, $placeOrder->getStatusCode());

        $cancel = $this->postJson('/api/v1/orders/ORD-NOPE/cancel');
        $this->assertNotSame(403, $cancel->getStatusCode());
    }
}
