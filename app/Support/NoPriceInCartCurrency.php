<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Contracts\Priceable;

/**
 * The product has no price in the cart's currency. No cart line is stored
 * without one (Shopper's CartManager would store it at 0): every add path
 * refuses it, and the login merge leaves such a guest line where it is.
 */
final class NoPriceInCartCurrency extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct(__('Harga produk belum tersedia.'));
    }

    /**
     * @throws self
     */
    public static function guard(Cart $cart, Priceable $purchasable): void
    {
        $price = $purchasable->getPrice($cart->currency_code);

        if ($price === null || (int) $price->amount <= 0) {
            throw new self;
        }
    }
}
