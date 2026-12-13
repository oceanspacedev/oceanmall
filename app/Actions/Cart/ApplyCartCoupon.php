<?php

declare(strict_types=1);

namespace App\Actions\Cart;

use App\Models\CartCheckout;
use App\Support\CartGone;
use App\Support\CartLock;
use App\Support\CartPricing;
use Closure;
use Illuminate\Support\Facades\DB;
use Shopper\Cart\CartManager;
use Shopper\Cart\Exceptions\CartCompletedException;
use Shopper\Cart\Exceptions\InvalidDiscountException;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Pipelines\CartPipelineContext;
use Shopper\Core\Models\Discount;
use Throwable;

/**
 * Puts a coupon on the cart only when it takes something off. A coupon that
 * takes nothing off this cart (below its minimum, no matching product) is
 * refused and the cart is left as it was: the coupon it had still applies,
 * and the checkout picked for it stays. The same coupon applied again for
 * the same discount changes nothing either. Any other change voids the
 * delivery picked for the old total, in the same transaction. The line
 * adjustments are written for the coupon the cart holds then (CartPricing).
 */
final readonly class ApplyCartCoupon
{
    public function __construct(
        private CartManager $manager,
        private CartPricing $pricing,
    ) {}

    /**
     * @param  (Closure(Cart): void)|null  $guard  Checks the cart once held and read again (ShownCart::confirmHeld()): throws to change nothing
     *
     * @throws InvalidDiscountException
     * @throws CartCompletedException
     * @throws CartGone
     */
    public function handle(Cart $cart, Discount $discount, ?Closure $guard = null): CouponOutcome
    {
        DB::beginTransaction();

        try {
            // The cart first, then the coupon (CartLock): an order or another
            // coupon change on this cart waits here holding nothing.
            CartLock::hold($cart);
            $cart->refresh();

            if ($guard !== null) {
                $guard($cart);
            }

            if ($cart->isCompleted()) {
                throw new CartCompletedException;
            }

            Discount::query()->whereKey($discount->getKey())->sharedLock()->value('id');
            $before = $this->outcomeOf($cart, $this->pricing->quote($cart));
            $this->manager->applyCoupon($cart, $discount->code);
            $after = $this->outcomeOf($cart, $this->pricing->persistAdjustments($cart));
        } catch (Throwable $e) {
            DB::rollBack();

            if (! $e instanceof CartGone) {
                $cart->refresh();
            }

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

        // The buyer is using this cart: carts:prune keeps it.
        $cart->touch();
        DB::commit();

        return $after === $before ? CouponOutcome::Unchanged : CouponOutcome::Applied;
    }

    /**
     * The coupon on the cart and what it takes off the cart's total.
     *
     * @return array{coupon: string|null, discount: int, total: int}
     */
    private function outcomeOf(Cart $cart, CartPipelineContext $context): array
    {
        return [
            'coupon' => $cart->coupon_code,
            'discount' => (int) $context->discountTotal,
            'total' => (int) $context->total,
        ];
    }
}
