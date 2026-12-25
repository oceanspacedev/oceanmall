<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;
use Shopper\Cart\Models\Cart;
use Shopper\Cart\Models\CartLine;

final class CustomerCatalogPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function product(Product $product, ?string $currency = null): array
    {
        $product->append(['thumbnail', 'images']);
        $price = $product->prices->first();
        if (! $price && $product->relationLoaded('variants')) {
            $price = $product->variants
                ->flatMap(static fn ($variant) => $variant->prices)
                ->sortBy('amount')
                ->first();
        }

        return [
            'id' => $product->id,
            'name' => $product->name,
            'slug' => $product->slug,
            'thumbnail' => $product->thumbnail,
            'images' => $product->images,
            'brand' => $product->brand ? [
                'id' => $product->brand->id,
                'name' => $product->brand->name,
                'slug' => $product->brand->slug,
            ] : null,
            'price' => $price?->amount,
            'compare_price' => $price?->compare_amount,
            'currency' => $currency ?? current_currency(),
        ];
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return list<array<string, mixed>>
     */
    public function products(Collection $products): array
    {
        $currency = current_currency();
        $soldOut = SoldOut::among($products);

        return $products->map(fn (Product $product): array => [
            ...$this->product($product, $currency),
            'sold_out' => $soldOut[(int) $product->id] ?? false,
        ])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function emptyCart(): array
    {
        return [
            'id' => null,
            'revision' => null,
            'currency' => shopper_currency(),
            'coupon_code' => null,
            'lines' => [],
            'totals' => [
                'subtotal' => 0,
                'discount' => 0,
                'tax' => 0,
                'tax_inclusive' => true,
                'total' => 0,
            ],
        ];
    }

    /**
     * @param  list<string>  $notices  What reading the cart changed (RefreshCartLines), told once
     * @return array<string, mixed>
     */
    public function cart(Cart $cart, mixed $context, array $notices = []): array
    {
        $cart->loadMissing(['lines.purchasable.media']);
        $shortages = CartStock::shortages($cart);

        return [
            'id' => $cart->id,
            // What this answer shows, sent back by Buy Now (ShownCart): the
            // lines and coupon serialized here, not a second read of them.
            'revision' => ShownCart::revisionOf($cart->lines, $cart->coupon_code),
            'currency' => $cart->currency_code,
            'coupon_code' => $cart->coupon_code,
            'notices' => $notices,
            'lines' => $cart->lines->map(function (CartLine $line) use ($shortages): array {
                $purchasable = $line->purchasable;

                return [
                    'id' => $line->id,
                    'quantity' => (int) $line->quantity,
                    'unit_price' => (int) $line->unit_price_amount,
                    'name' => $this->purchasableName($purchasable),
                    'variant' => $this->purchasableVariantName($purchasable),
                    'slug' => $this->purchasableSlug($purchasable),
                    'thumbnail' => $this->purchasableThumbnail($purchasable),
                    'purchasable_type' => $line->purchasable_type,
                    'purchasable_id' => $line->purchasable_id,
                    // Units left when the line asks for more, else null.
                    'stock_left' => $shortages[(int) $line->id] ?? null,
                ];
            })->values()->all(),
            'totals' => $context ? [
                'subtotal' => (int) ($context->subtotal ?? 0),
                'discount' => (int) ($context->discountTotal ?? 0),
                'tax' => (int) ($context->taxTotal ?? 0),
                'tax_inclusive' => (int) ($context->taxTotal ?? 0) === 0 || (bool) ($context->taxInclusive ?? false),
                'total' => (int) ($context->total ?? 0),
            ] : [
                'subtotal' => 0,
                'discount' => 0,
                'tax' => 0,
                'tax_inclusive' => true,
                'total' => 0,
            ],
        ];
    }

    private function purchasableName(mixed $purchasable): string
    {
        if ($purchasable instanceof ProductVariant) {
            $purchasable->loadMissing('product');
            $productName = (string) ($purchasable->product?->name ?? '');
            if ($productName !== '') {
                return $productName;
            }
        }

        return is_object($purchasable) ? (string) ($purchasable->name ?? '') : '';
    }

    private function purchasableVariantName(mixed $purchasable): ?string
    {
        if (! $purchasable instanceof ProductVariant) {
            return null;
        }

        $variant = trim((string) ($purchasable->name ?? ''));
        $product = trim((string) ($purchasable->product?->name ?? ''));
        if ($variant === '' || $variant === $product) {
            return null;
        }

        return $variant;
    }

    public function purchasableSlug(mixed $purchasable): ?string
    {
        if ($purchasable instanceof Product) {
            $slug = $purchasable->slug;

            return is_string($slug) && $slug !== '' ? $slug : null;
        }

        if ($purchasable instanceof ProductVariant) {
            $purchasable->loadMissing('product');
            $slug = $purchasable->product?->slug;

            return is_string($slug) && $slug !== '' ? $slug : null;
        }

        return null;
    }

    public function purchasableThumbnail(mixed $purchasable): mixed
    {
        if (is_object($purchasable) && method_exists($purchasable, 'getAttribute')) {
            $thumbnail = $purchasable->thumbnail ?? null;
            if (is_string($thumbnail) && $thumbnail !== '') {
                return $thumbnail;
            }

            $firstImage = $purchasable->images[0]['url'] ?? null;
            if (is_string($firstImage) && $firstImage !== '') {
                return $firstImage;
            }
        }

        if ($purchasable instanceof ProductVariant) {
            $purchasable->loadMissing('product.media');
            $parent = $purchasable->product;

            if ($parent !== null) {
                $parentThumbnail = $parent->thumbnail ?? null;
                if (is_string($parentThumbnail) && $parentThumbnail !== '') {
                    return $parentThumbnail;
                }

                $parentImage = $parent->images[0]['url'] ?? null;
                if (is_string($parentImage) && $parentImage !== '') {
                    return $parentImage;
                }
            }
        }

        return null;
    }
}
