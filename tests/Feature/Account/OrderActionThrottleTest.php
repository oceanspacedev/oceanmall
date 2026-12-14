<?php

declare(strict_types=1);

namespace Tests\Feature\Account;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Cancel, return, payment proof and confirm received share one budget, web and app together. */
final class OrderActionThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_app_order_actions_are_limited_like_the_web(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        foreach (['cancel', 'returns', 'payment-proof', 'confirm-received'] as $action) {
            for ($attempt = 1; $attempt <= 2; $attempt++) {
                $this->postJson("/api/v1/orders/ORD-UNKNOWN/{$action}")->assertNotFound();
            }
        }
        $this->postJson('/api/v1/orders/ORD-UNKNOWN/cancel')->assertNotFound();
        $this->postJson('/api/v1/orders/ORD-UNKNOWN/returns')->assertNotFound();

        foreach (['cancel', 'returns', 'payment-proof', 'confirm-received'] as $action) {
            $this->postJson("/api/v1/orders/ORD-UNKNOWN/{$action}")->assertTooManyRequests();
        }

        // The web routes spend the same budget.
        $this->actingAs($user)->post('/account/orders/999999/confirm-received')->assertTooManyRequests();
    }

    public function test_cart_traffic_does_not_spend_the_order_action_budget(): void
    {
        $this->actingAs(User::factory()->create());

        for ($attempt = 1; $attempt <= 11; $attempt++) {
            $this->delete(route('shop.cart.clear'), ['cart_id' => $this->shownCartId()]);
        }

        $this->post('/account/orders/999999/cancel')->assertNotFound();
    }
}
