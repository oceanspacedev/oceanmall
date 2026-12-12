<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * The payment method a token-authenticated app customer picked last, which
 * the checkout endpoint echoes. Where the order ships and the delivery
 * picked for it live in the cart's CartCheckout.
 */
final class CustomerCheckoutState
{
    private const TTL_SECONDS = 7200;

    /**
     * @return array<string, mixed>|null
     */
    public function payment(User $user): ?array
    {
        $payment = Cache::get($this->key($user));

        return is_array($payment) ? $payment : null;
    }

    /**
     * @param  array<string, mixed>  $method
     */
    public function putPayment(User $user, array $method): void
    {
        Cache::put($this->key($user), $method, now()->addSeconds(self::TTL_SECONDS));
    }

    public function forget(User $user): void
    {
        Cache::forget($this->key($user));
    }

    private function key(User $user): string
    {
        return 'customer-checkout-payment:'.$user->id;
    }
}
