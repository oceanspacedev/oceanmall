<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\CartCheckout;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * The payment method remembered for a token-authenticated app customer, for
 * the checkout version it was picked for; the checkout endpoint echoes it
 * while the cart's CartCheckout is still at that version. Where the order
 * ships and the delivery picked for it live in the cart's CartCheckout.
 *
 * Nothing remembers a method any more: app place order wrote the submitted
 * method before it could be refused, so a refused submit on one device
 * changed the method another device showed. Entries the previous release
 * wrote are still echoed and voided until they expire, two hours after.
 */
final class CustomerCheckoutState
{
    /**
     * The method picked for the checkout as stored in $delivery; none once
     * the delivery changed (in the app or on web).
     *
     * @return array<string, mixed>|null
     */
    public function payment(User $user, CartCheckout $delivery): ?array
    {
        $remembered = Cache::get($this->key($user));

        return is_array($remembered) && is_array($remembered['method'] ?? null) && ($remembered['for'] ?? null) === $delivery->version()
            ? $remembered['method']
            : null;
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
