<?php

declare(strict_types=1);

namespace App\Actions\Cart;

use App\Models\CartCheckout;
use App\Support\CartLock;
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
    public function handle(Cart $cart): void
    {
        DB::transaction(static function () use ($cart): void {
            CartLock::hold($cart);
            $cart->refresh();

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
