<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;
use Shopper\Cart\Models\Cart;

/**
 * The one point where writes to a cart line up. Every transaction that
 * writes a cart's coupon, its line adjustments, its checkout row
 * (App\Models\CartCheckout) or its address holds the cart row first, and
 * only then locks anything else, in this order:
 *
 *   0. the customer's users row (holdCustomer(), FOR NO KEY UPDATE), only
 *      where a transaction picks, creates or deletes the customer's carts:
 *      CustomerCart and DeleteCustomerAccount;
 *   1. the cart row (hold(), FOR UPDATE);
 *   2. discount rows (CreateOrder FOR UPDATE, ApplyCartCoupon FOR SHARE);
 *   3. the cart's own rows: cart_checkouts, lines, adjustments, tax lines,
 *      addresses (in any order: no other writer reaches them without step 1);
 *   4. stock rows (StockLock: products by id, then variants by id);
 *   5. order and payment rows.
 *
 * A second writer on the same cart waits at step 1 holding nothing, so it
 * can never hold a row the first one needs. Shopper's CreateOrderFromCartAction
 * locks the cart row again later in the order transaction, which a
 * transaction that already holds it passes straight through.
 */
final class CartLock
{
    /**
     * Holds the customer's users row until the transaction ends, before any
     * cart: the customer's open cart is picked, created or deleted by one
     * transaction at a time. FOR NO KEY UPDATE on PostgreSQL, so an order
     * written for the customer (its foreign key takes KEY SHARE) never waits
     * for it.
     */
    public static function holdCustomer(User $user): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('CartLock::holdCustomer() runs inside the transaction it serializes.');
        }

        $user->newQueryWithoutScopes()
            ->whereKey($user->getKey())
            ->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)
            ->value($user->getKeyName());
    }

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
