<?php

declare(strict_types=1);

namespace Tests\Feature\Komerce;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Each Komerce webhook has its own budget per sender address. */
final class WebhookRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_burst_on_one_webhook_never_throttles_the_others(): void
    {
        config(['komerce.webhook_per_minute' => 3]);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->assertNotSame(429, $this->postJson(route('webhooks.komerce.delivery'), [])->status());
        }
        $this->postJson(route('webhooks.komerce.delivery'), [])->assertTooManyRequests();

        $this->assertNotSame(429, $this->postJson(route('webhooks.komerce.payment'), [])->status());
        $this->assertNotSame(429, $this->postJson(route('webhooks.komerce.qrisly'), [])->status());
    }

    public function test_storefront_traffic_from_the_same_address_does_not_spend_the_webhook_budget(): void
    {
        for ($attempt = 1; $attempt <= 61; $attempt++) {
            $this->get(route('shop.search', ['q' => 'kopi']));
        }

        $this->assertNotSame(429, $this->postJson(route('webhooks.komerce.payment'), [])->status());
    }

    public function test_the_default_budget_takes_a_provider_burst(): void
    {
        $this->assertSame(600, config('komerce.webhook_per_minute'));
    }
}
