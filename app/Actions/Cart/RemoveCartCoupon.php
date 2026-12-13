<?php

declare(strict_types=1);

namespace App\Actions\Cart;

use App\Models\CartCheckout;
use App\Support\CartLock;
use Closure;
use Illuminate\Support\Facades\DB;
use Shopper\Cart\CartManager;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLineAdjustment;

/**
 * Takes the coupon off the cart with the line adjustments it left, and voids
 * the delivery picked for the discounted total, in one transaction that
 * holds the cart first (CartLock). A cart ordered meanwhile is left as it is.
 */
final class RemoveCartCoupon
{
    /**
     * @param  (Closure(Cart): void)|null  $guard  Checks the cart once held and read again (ShownCart::confirmHeld()): throws to change nothing
     */
    public function handle(Cart $cart, ?Closure $guard = null): void
    {
        DB::transaction(static function () use ($cart, $guard): void {
            CartLock::hold($cart);
            $cart->refresh();

            if ($guard !== null) {
                $guard($cart);
            }

            if ($cart->isCompleted()) {
                return;
            }

            resolve(CartManager::class)->removeCoupon($cart);
            CartLineAdjustment::query()->whereIn('cart_line_id', $cart->lines()->select('id'))->delete();
            CartCheckout::forgetDelivery($cart);
            // The buyer is using this cart: carts:prune keeps it.
            $cart->touch();
        });
    }
}
