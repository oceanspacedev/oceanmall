<?php

declare(strict_types=1);

namespace App\Actions\Cart;

use App\Models\CartCheckout;
use App\Support\CartLock;
use Illuminate\Support\Facades\DB;
use Shopper\Cart\CartManager;
use Shopper\Cart\Exceptions\CartCompletedException;
use Shopper\Cart\Exceptions\InvalidDiscountException;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Models\Discount;
use Throwable;

/**
 * Puts a coupon on the cart only when it takes something off. A coupon that
 * takes nothing off this cart (below its minimum, no matching product) is
 * refused and the cart is left as it was: the coupon it had still applies,
 * and the checkout picked for it stays. The same coupon applied again for
 * the same discount changes nothing either. Any other change voids the
 * delivery picked for the old total, in the same transaction.
 */
final class ApplyCartCoupon
{
    /**
     * @throws InvalidDiscountException
     * @throws CartCompletedException
     */
    public function handle(Cart $cart, Discount $discount): CouponOutcome
    {
        $manager = resolve(CartManager::class);

        DB::beginTransaction();

        try {
            // The cart first, then the coupon (CartLock): an order or another
            // coupon change on this cart waits here holding nothing.
            CartLock::hold($cart);
            $cart->refresh();

            if ($cart->isCompleted()) {
                throw new CartCompletedException;
            }

            Discount::query()->whereKey($discount->getKey())->sharedLock()->value('id');
            $before = $this->discountOf($cart, $manager);
            $manager->applyCoupon($cart, $discount->code);
            $after = $this->discountOf($cart->refresh(), $manager);
        } catch (Throwable $e) {
            DB::rollBack();
            $cart->refresh();

            throw $e;
        }

        if ($after['discount'] <= 0) {
            DB::rollBack();
            $cart->refresh();

            return CouponOutcome::Refused;
        }

        if ($after !== $before) {
            CartCheckout::forgetDelivery($cart);
        }

        DB::commit();

        return $after === $before ? CouponOutcome::Unchanged : CouponOutcome::Applied;
    }

    /**
     * The coupon on the cart and what it takes off the cart's total now.
     *
     * @return array{coupon: string|null, discount: int, total: int}
     */
    private function discountOf(Cart $cart, CartManager $manager): array
    {
        $context = $manager->calculate($cart);

        return [
            'coupon' => $cart->coupon_code,
            'discount' => (int) $context->discountTotal,
            'total' => (int) $context->total,
        ];
    }
}
