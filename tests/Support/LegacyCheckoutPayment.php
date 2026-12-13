<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\CartCheckout;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * A payment method remembered the way app place order of the previous
 * release wrote it. CustomerCheckoutState still echoes and voids such
 * entries until they expire; nothing writes them any more.
 */
final class LegacyCheckoutPayment
{
    /**
     * @param  array<string, mixed>  $method
     */
    public static function remember(User $user, array $method, CartCheckout $pickedFor): void
    {
        Cache::put('customer-checkout-payment:'.$user->id, ['method' => $method, 'for' => $pickedFor->version()], now()->addHours(2));
    }
}
