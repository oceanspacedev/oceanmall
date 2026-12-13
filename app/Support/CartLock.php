<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use LogicException;
use Shopper\Cart\Models\Cart;

/**
 * The one point where writes to a cart line up. Every transaction that
 * writes a cart's coupon, its line adjustments, its checkout row
 * (App\Models\CartCheckout) or its address holds the cart row first, and
 * only then locks anything else, in this order:
 *
 *   1. the cart row (this lock, FOR UPDATE);
 *   2. discount rows (CreateOrder FOR UPDATE, ApplyCartCoupon FOR SHARE);
 *   3. the cart's own rows: cart_checkouts, lines, adjustments, tax lines,
 *      addresses (in any order: no other writer reaches them without step 1);
 *   4. order, stock and payment rows.
 *
 * CustomerCart alone holds the customer's users row before step 1 (FOR NO
 * KEY UPDATE, which an order's foreign key on the customer never waits for)
 * to pick or create the customer's open cart. CreateOrder holds the stock
 * rows of the order's lines at step 4 by table and id, before Shopper
 * reserves them line by line.
 *
 * A second writer on the same cart waits at step 1 holding nothing, so it
 * can never hold a row the first one needs. Shopper's CreateOrderFromCartAction
 * locks the cart row again later in the order transaction, which a
 * transaction that already holds it passes straight through.
 */
final class CartLock
{
    /**
     * Holds the cart row until the transaction ends. Call it as the first
     * statement of the transaction.
     */
    public static function hold(Cart $cart): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('CartLock::hold() runs inside the transaction it serializes.');
        }

        $cart->newQuery()->whereKey($cart->getKey())->lockForUpdate()->value($cart->getKeyName());
    }
}
