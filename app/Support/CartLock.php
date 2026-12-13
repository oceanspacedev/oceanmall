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
 *   0b. the guest token (holdGuestToken(), a transaction-scoped advisory
 *      lock), only where a transaction looks up or creates the token's
 *      guest cart: CustomerCart::forGuest() (the app's add to cart) and
 *      BuyNow. Nothing that holds a cart asks for it (the login merge,
 *      the prune and an account deletion never do), so it cannot close a
 *      cycle;
 *   1. the cart row (hold(), FOR UPDATE); a transaction that holds several
 *      carts holds them in id order (a login merge, holdCustomerCarts());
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
    /** The advisory lock space of guest tokens (holdGuestToken()); the token's hash is the key within it. */
    private const int GUEST_TOKEN_LOCK = 41_001;

    /**
     * Holds the customer's users row until the transaction ends, before any
     * cart: the customer's open cart is picked, created or deleted by one
     * transaction at a time. FOR NO KEY UPDATE on PostgreSQL, so an order
     * written for the customer (its foreign key takes KEY SHARE) never waits
     * for it.
     *
     * @throws CustomerGone The account was deleted meanwhile
     */
    public static function holdCustomer(User $user): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('CartLock::holdCustomer() runs inside the transaction it serializes.');
        }

        $held = $user->newQueryWithoutScopes()
            ->whereKey($user->getKey())
            ->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)
            ->value($user->getKeyName());

        // Deleted while this waited (DeleteCustomerAccount holds it first):
        // nothing is picked, created or adopted for an account that is gone.
        if ($held === null) {
            throw new CustomerGone;
        }
    }

    /**
     * Holds the guest token until the transaction ends, after the customer
     * (if any) and before any cart: one transaction at a time looks the
     * token's open guest cart up and creates it when there is none, so two
     * first writes (Buy Now and an add) never each create one. A row lock
     * cannot do this, since there is no row yet; a unique index cannot
     * either, since carts the old race left may already share a token.
     *
     * A PostgreSQL advisory lock (released at commit or rollback, taken
     * again by the same session for free). SQLite (tests, local) has no
     * advisory locks: its database lock lets one writer through at a time,
     * and the race is replayed on PostgreSQL (GuestCartTokenPostgresTest).
     */
    public static function holdGuestToken(string $token): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('CartLock::holdGuestToken() runs inside the transaction it serializes.');
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(?, hashtext(?))', [self::GUEST_TOKEN_LOCK, $token]);
        }
    }

    /**
     * Holds every cart of the customer, open or ordered, in id order, right
     * after the customer (holdCustomer()) and before any row a cart owns:
     * an address save, a coupon or an order holds its cart before its
     * address and lines, so a deletion that reached those rows first would
     * wait for the cart while the other waited for them.
     *
     * @return list<int> The ids of the carts held
     */
    public static function holdCustomerCarts(User $user): array
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('CartLock::holdCustomerCarts() runs inside the transaction it serializes.');
        }

        return Cart::query()
            ->where('customer_id', $user->getKey())
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Holds the cart row until the transaction ends. Call it as the first
     * statement of the transaction.
     *
     * @throws CartGone The cart was deleted meanwhile (an account deletion
     *                  or the prune committed while this waited): the write
     *                  stops before it touches a row the cart owned
     */
    public static function hold(Cart $cart): void
    {
        if (! self::holdIfPresent($cart)) {
            throw new CartGone;
        }
    }

    /**
     * hold() for a transaction that decides itself what a cart gone
     * meanwhile means (the login merge, the country switch, the prune).
     *
     * @return bool Whether the cart is still there
     */
    public static function holdIfPresent(Cart $cart): bool
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('CartLock::hold() runs inside the transaction it serializes.');
        }

        return $cart->newQuery()->whereKey($cart->getKey())->lockForUpdate()->value($cart->getKeyName()) !== null;
    }
}
