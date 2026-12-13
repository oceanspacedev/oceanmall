<?php

declare(strict_types=1);

namespace App\Actions\Cart;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\CartOwner;
use App\Support\NoPriceInCartCurrency;
use InvalidArgumentException;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Enum\ProductType;

/**
 * The web storefront's add to cart. The session's cart is looked up, or
 * created (in the zone and currency the session selected), and the line
 * written in one transaction that holds the owner first (CartOwner::web():
 * the customer, or the guest's browser session), then the cart: two first
 * adds of one session share the cart the first one created, and a refused
 * add (no price, no stock) leaves no new cart behind.
 */
final readonly class AddToCart
{
    public function __construct(
        private ChangeCartLines $lines,
    ) {}

    public function handle(Product $product, ?ProductVariant $variant = null, int $quantity = 1): CartLine
    {
        if ($variant === null && $product->variants()->exists()) {
            throw new InvalidArgumentException('Pilih varian produk sebelum menambah ke keranjang.');
        }

        if ($product->type === ProductType::External) {
            throw new InvalidArgumentException('Produk eksternal tidak dapat dibeli melalui keranjang.');
        }

        $purchasable = $variant ?? $product;

        return CartOwner::web()->write(function (Cart $cart) use ($purchasable, $quantity): CartLine {
            NoPriceInCartCurrency::guard($cart, $purchasable);

            return $this->lines->add($cart, $purchasable, $quantity);
        }, create: newWebCartAttributes());
    }
}
