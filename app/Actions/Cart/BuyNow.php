<?php

declare(strict_types=1);

namespace App\Actions\Cart;

use App\Models\User;
use App\Support\CartChanged;
use App\Support\CartGone;
use App\Support\CartLock;
use App\Support\CustomerCart;
use App\Support\CustomerGone;
use App\Support\NoPriceInCartCurrency;
use App\Support\ShownCart;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Shopper\Cart\Exceptions\CartCompletedException;
use Shopper\Cart\Exceptions\InsufficientStockException;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Contracts\Priceable;

/**
 * The app's "Beli sekarang" (POST /api/v1/cart/buy-now): the cart the screen
 * showed holds only this product at this quantity, or nothing changes. One
 * transaction, in the global lock order:
 *
 *   1. the customer (CartLock::holdCustomer()), as every transaction that
 *      picks, creates or deletes the customer's carts;
 *   1b. the device's guest token (CartLock::holdGuestToken()), as every
 *      transaction that looks up or creates the token's guest cart;
 *   2. the cart the screen showed, compared before anything is written
 *      (ShownCart::target()), or a new one for a screen that showed none,
 *      and the device's guest cart (X-Cart-Token), the lower id first;
 *   3. the guest cart is absorbed: its lines would join the account cart
 *      at the next cart read (the login merge) and Buy Now replaces them
 *      with the account cart's own, so it goes now, and that next read
 *      shows what Buy Now left;
 *   4. the lines are replaced (ChangeCartLines::replaceWith()), once the
 *      held cart is compared again and the price in its currency and the
 *      stock pass.
 *
 * A refusal rolls everything back: the shown cart, the guest cart, and a
 * cart created for a screen that showed none.
 */
final readonly class BuyNow
{
    public function __construct(
        private CustomerCart $carts,
        private ChangeCartLines $lines,
    ) {}

    /**
     * @throws CartChanged Not the cart the screen showed, or it changed since
     * @throws CartGone
     * @throws CustomerGone
     * @throws NoPriceInCartCurrency
     * @throws InvalidArgumentException
     * @throws InsufficientStockException
     * @throws CartCompletedException
     */
    public function handle(?User $user, ?string $guestToken, ShownCart $shown, Model&Priceable $purchasable, int $quantity): Cart
    {
        return DB::transaction(function () use ($user, $guestToken, $shown, $purchasable, $quantity): Cart {
            if ($user instanceof User) {
                CartLock::holdCustomer($user);
            }

            // Before the token's cart is looked up: a first add creating it
            // meanwhile is waited for, and this one creates none beside it.
            if (is_string($guestToken)) {
                CartLock::holdGuestToken($guestToken);
            }

            $cart = $shown->target($this->carts) ?? ($user instanceof User
                ? $this->carts->current($user)
                : $this->carts->forGuest((string) $guestToken));
            $guest = $user instanceof User && is_string($guestToken) ? $this->carts->findGuest($guestToken) : null;

            $held = array_filter([$cart, $guest]);
            usort($held, static fn (Cart $a, Cart $b): int => $a->id <=> $b->id);

            foreach ($held as $one) {
                CartLock::holdIfPresent($one);
            }

            if ($guest instanceof Cart) {
                self::absorb($guest, (string) $guestToken);
            }

            $this->lines->replaceWith($cart, $purchasable, $quantity, $shown->heldCheck());

            return $cart;
        });
    }

    /**
     * Deletes the guest cart, held, while it is still this token's open
     * guest cart (a login merge or an order may have taken it meanwhile).
     */
    private static function absorb(Cart $guest, string $guestToken): void
    {
        $held = Cart::query()->whereKey($guest->getKey())->whereNull('customer_id')->whereNull('completed_at')->first();

        if (! $held instanceof Cart || data_get($held->metadata, 'guest_token') !== $guestToken) {
            return;
        }

        CartLine::query()->where('cart_id', $held->id)->delete();
        $held->addresses()->delete();
        $held->delete();
    }
}
