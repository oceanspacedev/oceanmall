<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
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
}
