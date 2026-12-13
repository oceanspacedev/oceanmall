<?php

declare(strict_types=1);

namespace App\Actions\Cart;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\WebCart;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Shopper\Cart\CartSessionManager;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;
use Shopper\Core\Enum\ProductType;
use Throwable;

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
        $cart = resolve(WebCart::class)->current();

        if ($cart instanceof Cart) {
            return $this->addTo($cart, $purchasable, $quantity);
        }

        // The session's first cart is created with the line or not at all:
        // a refused add leaves no empty cart for later adds to use.
        try {
            return DB::transaction(fn (): CartLine => $this->addTo(cartSession(), $purchasable, $quantity));
        } catch (Throwable $e) {
            resolve(CartSessionManager::class)->forget();

            throw $e;
        }
    }

    private function addTo(Cart $cart, Product|ProductVariant $purchasable, int $quantity): CartLine
    {
        $price = $purchasable->getPrice($cart->currency_code);

        if (! $price || (int) $price->amount <= 0) {
            throw new InvalidArgumentException('Harga produk belum tersedia.');
        }

        return $this->lines->add($cart, $purchasable, $quantity);
    }
}
