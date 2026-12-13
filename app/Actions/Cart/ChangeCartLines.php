<?php

declare(strict_types=1);

namespace App\Actions\Cart;

use App\Models\CartCheckout;
use App\Support\CartLock;
use App\Support\CartPricing;
use App\Support\CustomerCart;
use App\Support\NoPriceInCartCurrency;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Shopper\Cart\CartManager;
use Shopper\Cart\Exceptions\CartCompletedException;
use Shopper\Cart\Exceptions\InsufficientStockException;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Contracts\Priceable;

/**
 * Adds, changes and removes a cart's lines (web, app and the login merge) in
 * a transaction that holds the cart row first (CartLock), on the cart as
 * stored then, writes the coupon's line adjustments for the new contents
 * (CartPricing), voids the delivery picked for the old contents and touches
 * the cart (carts:prune counts it as used) in the same transaction.
 *
 * Removing a line deletes its coupon adjustments with it (the foreign key
 * cascades), and an order or a coupon change rewrites those adjustments: a
 * removal that locked the line before the cart could wait on an adjustment
 * the order held while the order waited on that line (PostgreSQL 40P01).
 * Here a line change on a cart being ordered waits for the order holding
 * nothing, then finds the cart ordered and changes nothing.
 */
final readonly class ChangeCartLines
{
    public function __construct(
        private CartManager $manager,
        private CartPricing $pricing,
    ) {}

    /**
     * Adds the quantity to the cart's line of this product, at most
     * CustomerCart::MAX_LINE_QUANTITY on the line. A product without a
     * price in the cart's currency is refused.
     *
     * @throws NoPriceInCartCurrency
     * @throws InvalidArgumentException
     * @throws InsufficientStockException
     * @throws CartCompletedException
     */
    public function add(Cart $cart, Model&Priceable $purchasable, int $quantity): CartLine
    {
        return $this->change($cart, function (Cart $cart) use ($purchasable, $quantity): CartLine {
            NoPriceInCartCurrency::guard($cart, $purchasable);

            if ((int) $this->lineOf($cart, $purchasable)?->quantity + $quantity > CustomerCart::MAX_LINE_QUANTITY) {
                throw new InvalidArgumentException('Maksimal '.CustomerCart::MAX_LINE_QUANTITY.' per produk dalam keranjang.');
            }

            return $this->manager->add($cart, $purchasable, $quantity);
        });
    }

    /**
     * Sets the cart's line of this product to exactly this quantity ("buy
     * now"). A product without a price in the cart's currency is refused.
     *
     * @throws NoPriceInCartCurrency
     * @throws InsufficientStockException
     * @throws CartCompletedException
     */
    public function set(Cart $cart, Model&Priceable $purchasable, int $quantity): CartLine
    {
        return $this->change($cart, function (Cart $cart) use ($purchasable, $quantity): CartLine {
            NoPriceInCartCurrency::guard($cart, $purchasable);

            $line = $this->lineOf($cart, $purchasable);

            return $line instanceof CartLine
                ? $this->manager->update($cart, $line->id, ['quantity' => $quantity])
                : $this->manager->add($cart, $purchasable, $quantity);
        });
    }

    /**
     * @throws InsufficientStockException
     * @throws CartCompletedException
     */
    public function update(Cart $cart, int $lineId, int $quantity): CartLine
    {
        return $this->change($cart, fn (Cart $cart): CartLine => $this->manager->update($cart, $lineId, ['quantity' => $quantity]));
    }

    /**
     * Removes the line; the cart's coupon goes with its last line.
     *
     * @throws CartCompletedException
     */
    public function remove(Cart $cart, int $lineId): void
    {
        $this->change($cart, function (Cart $cart) use ($lineId): void {
            $this->manager->remove($cart, $lineId);

            if (! $cart->lines()->exists() && filled($cart->coupon_code)) {
                $cart->forceFill(['coupon_code' => null])->save();
            }
        });
    }

    /**
     * Removes every line and the coupon.
     *
     * @param  (Closure(Cart): void)|null  $guard  Checks the cart once held and read again (ShownCart::confirmHeld()): throws to change nothing
     *
     * @throws CartCompletedException
     */
    public function clear(Cart $cart, ?Closure $guard = null): void
    {
        $this->change($cart, function (Cart $cart): void {
            $this->manager->clear($cart);
            $cart->forceFill(['coupon_code' => null])->save();
        }, $guard);
    }

    /**
     * "Buy now": the cart holds only this product at exactly this quantity
     * (its other lines and its coupon go), or nothing changes. One
     * transaction holds the cart, checks it ($guard), the price in the
     * cart's currency and the stock, and replaces the lines: a refused buy
     * leaves the cart as it was.
     *
     * @param  (Closure(Cart): void)|null  $guard  Checks the cart once held and read again (ShownCart::confirmHeld()): throws to change nothing
     *
     * @throws NoPriceInCartCurrency
     * @throws InvalidArgumentException
     * @throws InsufficientStockException
     * @throws CartCompletedException
     */
    public function replaceWith(Cart $cart, Model&Priceable $purchasable, int $quantity, ?Closure $guard = null): CartLine
    {
        return $this->change($cart, function (Cart $cart) use ($purchasable, $quantity): CartLine {
            NoPriceInCartCurrency::guard($cart, $purchasable);

            if ($quantity > CustomerCart::MAX_LINE_QUANTITY) {
                throw new InvalidArgumentException('Maksimal '.CustomerCart::MAX_LINE_QUANTITY.' per produk dalam keranjang.');
            }

            $this->manager->clear($cart);
            $cart->forceFill(['coupon_code' => null])->save();

            return $this->manager->add($cart, $purchasable, $quantity);
        }, $guard);
    }

    /**
     * @template T
     *
     * @param  Closure(Cart): T  $change
     * @param  (Closure(Cart): void)|null  $guard
     * @return T
     */
    private function change(Cart $cart, Closure $change, ?Closure $guard = null): mixed
    {
        return DB::transaction(function () use ($cart, $change, $guard): mixed {
            CartLock::hold($cart);
            $cart->refresh();

            if ($guard !== null) {
                $guard($cart);
            }

            if ($cart->isCompleted()) {
                throw new CartCompletedException;
            }

            $result = $change($cart);
            $this->pricing->persistAdjustments($cart);
            CartCheckout::forgetDelivery($cart);
            // The buyer is using this cart: carts:prune keeps it.
            $cart->touch();

            return $result;
        });
    }

    private function lineOf(Cart $cart, Model $purchasable): ?CartLine
    {
        $line = $cart->lines()
            ->where('purchasable_type', $purchasable->getMorphClass())
            ->where('purchasable_id', $purchasable->getKey())
            ->first();

        return $line instanceof CartLine ? $line : null;
    }
}
