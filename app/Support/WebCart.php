<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Models\Cart;

/**
 * The cart of a web session. A guest's is the cart the session holds. A
 * signed-in customer's is the customer's one open cart, whichever device
 * filled it (CustomerCart::open()), and the session is bound to it: the
 * cart page, the header badge, checkout and every cart action read the
 * cart the app shows. BindCustomerWebCart binds it before any of them runs,
 * so a read of Shopper's CartSessionManager in a web request gets it too.
 *
 * A guest cart a signed-in session still holds stays the session's: the
 * login merge is what moves a guest cart into the customer's.
 *
 * Reading never creates a cart: the first add does (cartSession()).
 *
 * Reads bind on their own; a cart-wide write from a page (empty the cart,
 * a coupon, the address, a payment prepared, the country switch) acts only
 * on the cart that page showed (shown(), or confirmShown() on the cart
 * CartOwner::write() holds).
 */
final readonly class WebCart
{
    public function __construct(
        private CartSessionManager $session,
        private CustomerCart $customers,
    ) {}

    public function current(): ?Cart
    {
        $cart = $this->session->current();
        $user = auth()->user();

        if (! $user instanceof User || ($cart instanceof Cart && $cart->customer_id === null)) {
            return $cart;
        }

        $open = $this->customers->open($user);

        if (! $open instanceof Cart) {
            // Another customer's cart is not this one's to read.
            if ($cart instanceof Cart) {
                $this->session->forget();
            }

            return null;
        }

        if ($open->id !== $cart?->id) {
            $this->session->use($open);
        }

        return $open;
    }

    /**
     * The session's cart (current()) for a cart-wide write from a page,
     * only while it is the cart the page showed: the page sends that
     * cart's id as `cart_id` (null when it showed none). A page loaded
     * before the app ordered or replaced its cart changes nothing, and
     * neither does a request without `cart_id` (a page loaded before this
     * check, open across the deploy): it is asked to reload.
     *
     * @throws CartChanged
     */
    public function shown(Request $request): ?Cart
    {
        if (! $request->exists('cart_id')) {
            throw CartChanged::outdatedPage();
        }

        $cart = $this->current();
        self::confirmShown($request, $cart);

        return $cart;
    }

    /**
     * shown()'s comparison for a write that holds the session's cart
     * (CartOwner::write()): $cart as held, null when the session has none.
     *
     * @throws CartChanged
     */
    public static function confirmShown(Request $request, ?Cart $cart): void
    {
        if (! $request->exists('cart_id')) {
            throw CartChanged::outdatedPage();
        }

        if ((int) $request->input('cart_id') !== (int) $cart?->id) {
            throw new CartChanged;
        }
    }
}
