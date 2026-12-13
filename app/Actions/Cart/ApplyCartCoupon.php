<?php

declare(strict_types=1);

namespace App\Actions\Cart;

use Illuminate\Support\Facades\DB;
use Shopper\Cart\CartManager;
use Shopper\Cart\Exceptions\InvalidDiscountException;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Discount;
use Throwable;

/**
 * Puts a coupon on the cart only when it takes something off. A coupon that
 * takes nothing off this cart (below its minimum, no matching product) is
 * refused and the cart is left as it was: the coupon it had still applies,
 * and the checkout picked for it stays.
 */
final class ApplyCartCoupon
{
    /**
     * @return bool Whether the coupon is now on the cart
     *
     * @throws InvalidDiscountException
     */
    public function handle(Cart $cart, Discount $discount): bool
    {
        $manager = resolve(CartManager::class);

        DB::beginTransaction();

        try {
            // Held before the cart row and the line adjustments that
            // reference the discount, the order CreateOrder::lockCoupon
            // takes them in, so the two never wait on each other.
            Discount::query()->whereKey($discount->getKey())->sharedLock()->value('id');
            $manager->applyCoupon($cart, $discount->code);
            $applies = $manager->calculate($cart->refresh())->discountTotal > 0;
        } catch (Throwable $e) {
            DB::rollBack();
            $cart->refresh();

            throw $e;
        }

        if ($applies) {
            DB::commit();

            return true;
        }

        DB::rollBack();
        $cart->refresh();

        return false;
    }
}
