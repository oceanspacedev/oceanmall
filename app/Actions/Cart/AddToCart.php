<?php

declare(strict_types=1);

namespace App\Actions\Cart;

use App\Models\Product;
use App\Models\ProductVariant;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Enum\ProductType;

final readonly class AddToCart
{
    public function __construct(
        private ChangeCartLines $lines,
    ) {}

    public function handle(Product $product, ?ProductVariant $variant = null, int $quantity = 1): CartLine
    {
        if ($variant === null && $product->variants()->exists()) {
            throw new \InvalidArgumentException('Pilih varian produk sebelum menambah ke keranjang.');
        }

        if ($product->type === ProductType::External) {
            throw new \InvalidArgumentException('Produk eksternal tidak dapat dibeli melalui keranjang.');
        }

        $cart = cartSession();
        $purchasable = $variant ?? $product;
        $price = $purchasable->getPrice($cart->currency_code);

        if (! $price || (int) $price->amount <= 0) {
            throw new \InvalidArgumentException('Harga produk belum tersedia.');
        }

        return $this->lines->add($cart, $purchasable, $quantity);
    }
}
