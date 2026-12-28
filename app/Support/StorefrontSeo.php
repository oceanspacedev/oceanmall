<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Str;

/**
 * Head tags for crawlers and link previews (WhatsApp, Facebook): the storefront has no SSR, so the
 * root Blade view prints them from this payload (resources/views/partials/seo.blade.php).
 *
 * @phpstan-type Seo array{title: string, description: string|null, canonical: string, image: string|null, type: string, price: array{amount: int|float, currency: string}|null, json_ld: array<string, mixed>|null}
 */
final class StorefrontSeo
{
    /** @return array{title: string, description: ?string, price: array{amount: int|float, currency: string}|null} */
    public static function productFacts(Product $product): array
    {
        $currency = current_currency();
        $amount = collect([$product->prices->min('amount')])
            ->merge($product->variants->map(static fn (ProductVariant $variant) => $variant->prices->min('amount')))
            ->filter(static fn ($value): bool => $value !== null)
            ->min();
        $price = $amount !== null
            ? ['amount' => is_no_division_currency($currency) ? (int) $amount : $amount / 100, 'currency' => $currency]
            : null;

        return [
            'title' => self::title($product->seo_title, $product->name),
            'description' => self::description($product->seo_description, $product->description),
            'price' => $price,
        ];
    }

    /** @return Seo */
    public static function product(array $product, array $facts): array
    {
        $canonical = route('shop.product', $product['slug']);
        $images = array_values(array_unique(array_filter([
            self::absolute($product['thumbnail']),
            ...array_map(static fn (array $image): ?string => self::absolute($image['url']), $product['images']),
        ])));
        $inStock = $product['variants']
            ? array_any($product['variants'], static fn (array $variant): bool => $variant['stock'] > 0)
            : $product['stock'] > 0;
        $price = $facts['price'];

        return [
            'title' => $facts['title'],
            'description' => $facts['description'],
            'canonical' => $canonical,
            'image' => $images[0] ?? null,
            'type' => 'product',
            'price' => $price,
            'json_ld' => array_filter([
                '@context' => 'https://schema.org',
                '@type' => 'Product',
                'name' => $product['name'],
                'description' => $facts['description'],
                'image' => $images ?: null,
                'sku' => filled($product['sku']) ? $product['sku'] : null,
                'brand' => $product['brand'] !== null ? ['@type' => 'Brand', 'name' => $product['brand']['name']] : null,
                'offers' => $price !== null ? [
                    '@type' => 'Offer',
                    'url' => $canonical,
                    'priceCurrency' => $price['currency'],
                    'price' => $price['amount'],
                    'availability' => match (true) {
                        $inStock => 'https://schema.org/InStock',
                        (bool) $product['allow_backorder'] => 'https://schema.org/BackOrder',
                        default => 'https://schema.org/OutOfStock',
                    },
                ] : null,
            ], static fn ($value): bool => $value !== null),
        ];
    }

    /** @return Seo */
    public static function category(Category $category, int $page): array
    {
        return [
            'title' => self::title($category->seo_title, $category->name),
            'description' => self::description($category->seo_description, $category->description),
            'canonical' => route('shop.category', $page > 1 ? [$category->slug, 'page' => $page] : $category->slug),
            'image' => self::absolute($category->thumbnail),
            'type' => 'website',
            'price' => null,
            'json_ld' => null,
        ];
    }

    /** @return Seo */
    public static function home(): array
    {
        return self::page(
            'Belanja online',
            'Belanja online di '.StoreIdentity::current()['name'].'. Pilih produk, cek ongkir sebelum membayar, dan lacak pesanan sampai tiba.',
            route('home'),
        );
    }

    /** The unfiltered catalogue; a filtered list points to it. @return Seo */
    public static function catalog(int $page): array
    {
        return self::page(
            'Belanja',
            'Katalog '.StoreIdentity::current()['name'].'. Cari produk, saring menurut kategori dan merek, lalu bandingkan harganya.',
            route('shop.index', $page > 1 ? ['page' => $page] : []),
        );
    }

    /** @return Seo */
    private static function page(string $title, string $description, string $canonical): array
    {
        return [
            'title' => $title,
            'description' => $description,
            'canonical' => $canonical,
            'image' => null,
            'type' => 'website',
            'price' => null,
            'json_ld' => null,
        ];
    }

    private static function title(?string $seoTitle, string $name): string
    {
        return filled($seoTitle) ? trim($seoTitle) : $name;
    }

    private static function description(?string $seoDescription, ?string $html): ?string
    {
        $text = filled($seoDescription)
            ? $seoDescription
            : html_entity_decode(strip_tags(str_replace('<', ' <', (string) $html)), ENT_QUOTES | ENT_HTML5);
        $text = Str::squish($text);

        return $text !== '' ? Str::limit($text, 160) : null;
    }

    private static function absolute(?string $url): ?string
    {
        return filled($url) ? url($url) : null;
    }
}
