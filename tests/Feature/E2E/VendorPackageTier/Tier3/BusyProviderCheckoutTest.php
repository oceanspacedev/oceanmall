<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier3;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;

/**
 * What a buyer meets while other pages hold all the places of a slow provider
 * (App\Support\ProviderGate): a retry, never a lost order or a remembered "no courier".
 */
final class BusyProviderCheckoutTest extends VendorPackageTierTestCase
{
    public function test_a_buyer_refused_by_a_busy_provider_can_try_again_and_pay(): void
    {
        config()->set('provider-gate.max_waiting', 1);
        $this->applyTier('starter');
        $customer = $this->apiCustomerWithCart($this->fixtures->createStockedProduct(100000, 10, 500), 1);

        $busy = $this->busy('komerce.shipping_cost');
        $this->apiSaveShippingAddress($customer)->assertOk();
        $this->apiLoadCheckout($customer)
            ->assertOk()
            ->assertJsonPath('data.shipping_rates', [])
            ->assertJsonPath('data.shipping_rates_failure.reason', 'unavailable');

        $busy->release();
        $this->assertNotSame([], $this->apiLoadCheckout($customer)->assertOk()->json('data.shipping_rates'));
        $this->apiPickShippingOption($customer, 'jne:REG')->assertOk();

        $busy = $this->busy('komerce.payment');
        $number = (string) $this->apiPlaceOrder($customer, $this->fixtures->paymentMethods['bca']->id)
            ->assertCreated()
            ->assertJsonPath('data.payment_action', null)
            ->assertJsonPath('data.can_retry_payment', true)
            ->json('data.number');
        $this->assertSame(PaymentStatus::Pending, Order::query()->where('number', $number)->firstOrFail()->payment_status);

        $busy->release();
        $this->apiRetryPayment($customer, $number)
            ->assertOk()
            ->assertJsonPath('data.payment_action.data.payment_id', 'KOMPAY-VA-1');
    }

    private function busy(string $service): Lock
    {
        $lock = Cache::lock("provider-gate:{$service}:1", 60);
        $this->assertTrue($lock->get());

        return $lock;
    }
}
