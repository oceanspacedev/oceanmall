<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;

/**
 * The cart an app screen showed, as a cart-wide write names it (`cart_id`;
 * null when the screen showed no cart): emptying the cart, applying or
 * removing a coupon, buy now. The cart the write acts on is found without
 * creating or merging one (the customer's open cart, else the guest
 * token's), compared with it before anything is written (target()), and
 * compared again once the write holds it (confirmHeld()): a refused write
 * changes neither the guest cart nor the account cart.
 *
 * A screen that showed no cart may act on an empty cart (or create one) but
 * never on a cart with lines: the website or another device filled it, and
 * the screen never showed it. A screen that sends the content revision it
 * showed (`cart_revision`, revision(); Buy Now) is also refused once the
 * cart holds anything else: lines added to a cart it showed empty, or a
 * cart changed since it showed it. Without it only the cart is compared.
 */
final readonly class ShownCart
{
    private function __construct(
        public ?int $id,
        private ?User $user,
        private ?string $guestToken,
        private ?string $revision = null,
    ) {}

    /**
     * Null when the request names no cart: an app build released before
     * `cart_id`, which acts on the account's open cart as before.
     */
    public static function from(Request $request, ?User $user, ?string $guestToken): ?self
    {
        if (! $request->exists('cart_id')) {
            return null;
        }

        $id = $request->input('cart_id');
        $revision = $request->input('cart_revision');

        return new self(
            $id === null || $id === '' ? null : (int) $id,
            $user,
            $guestToken,
            is_string($revision) && $revision !== '' ? $revision : null,
        );
    }

    /**
     * The revision of the cart as stored now: its lines read again, and the
     * coupon of $cart as loaded (a writer that holds the cart refreshed it).
     * What a held write compares with what the screen showed.
     */
    public static function revision(Cart $cart): string
    {
        return self::revisionOf(
            $cart->lines()->get(['id', 'purchasable_type', 'purchasable_id', 'quantity']),
            $cart->coupon_code,
        );
    }

    /**
     * What a screen shows the cart holding: these lines (product and
     * quantity, in the order they were added) and this coupon. An answer
     * names the revision of exactly the lines and coupon it serializes,
     * never of a second read that may already hold more. A line added,
     * removed or changed, or a coupon applied or removed, gives another
     * revision; prices and the delivery do not count.
     *
     * @param  iterable<CartLine>  $lines
     */
    public static function revisionOf(iterable $lines, ?string $coupon): string
    {
        $shown = collect($lines)
            ->sortBy(static fn (CartLine $line): int => (int) $line->getKey())
            ->map(static fn (CartLine $line): string => $line->purchasable_type.'#'.$line->purchasable_id.'x'.(int) $line->quantity)
            ->implode(',');

        return substr(hash('sha256', $shown.'|'.mb_strtoupper(trim((string) $coupon))), 0, 20);
    }

    /**
     * The cart a cart-wide app write acts on: the customer's open cart, else
     * the guest token's. Read only: nothing is created, merged or cleaned.
     * Also what the app shows after a refused write (GET /cart?read_only=1).
     */
    public static function find(CustomerCart $carts, ?User $user, ?string $guestToken): ?Cart
    {
        return match (true) {
            $user instanceof User => $carts->open($user),
            is_string($guestToken) => $carts->findGuest($guestToken),
            default => null,
        };
    }

    /**
     * The cart the write acts on, read only: never created, never merged.
     * Null when there is none (a screen that showed no cart may then create
     * one).
     *
     * @throws CartChanged It is not the cart the screen showed
     */
    public function target(CustomerCart $carts): ?Cart
    {
        $cart = self::find($carts, $this->user, $this->guestToken);

        if (! $this->shows($cart)) {
            throw new CartChanged;
        }

        return $cart;
    }

    /**
     * The same comparison on the cart as the write holds it (CartLock), read
     * again: still this customer's (or still the guest token's guest cart),
     * still open, still the cart the screen showed.
     *
     * @throws CartChanged
     */
    public function confirmHeld(Cart $cart): void
    {
        $owned = $this->user instanceof User
            ? (int) $cart->customer_id === (int) $this->user->getKey()
            : $cart->customer_id === null && is_string($this->guestToken) && data_get($cart->metadata, 'guest_token') === $this->guestToken;

        if (! $owned || $cart->isCompleted() || ! $this->shows($cart)) {
            throw new CartChanged;
        }
    }

    /**
     * The same comparison for a write that holds the requester's cart
     * (CartOwner::write()): $cart as held, or null when the requester has
     * none, which only a screen that showed none may act on.
     *
     * @throws CartChanged
     */
    public function confirm(?Cart $cart): void
    {
        if ($cart instanceof Cart) {
            $this->confirmHeld($cart);
        } elseif (! $this->shows(null)) {
            throw new CartChanged;
        }
    }

    /**
     * confirmHeld() for a cart writer to run once it holds the cart
     * (ChangeCartLines, ApplyCartCoupon, RemoveCartCoupon).
     *
     * @return Closure(Cart): void
     */
    public function heldCheck(): Closure
    {
        return $this->confirmHeld(...);
    }

    /**
     * Whether $cart is the cart a screen showed as $id: that cart, or for a
     * screen that showed none (null) no cart or an empty one. Also the rule
     * of the app's address writes (CartChanged::unlessShownBy()).
     */
    public static function names(?int $id, ?Cart $cart): bool
    {
        if ($id === null) {
            return ! $cart instanceof Cart || $cart->lines()->doesntExist();
        }

        return $cart instanceof Cart && (int) $cart->getKey() === $id;
    }

    private function shows(?Cart $cart): bool
    {
        return self::names($this->id, $cart)
            && ($this->revision === null || ! $cart instanceof Cart || hash_equals(self::revision($cart), $this->revision));
    }
}
