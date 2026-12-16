<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use App\Support\CatalogCache;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/** sitemap.xml: the storefront entry pages plus every published product and enabled category. */
final class SitemapController extends Controller
{
    /** Sitemap XML protocol caps a single sitemap file at 50,000 URLs. */
    private const int MAX_URLS = 50000;

    public function __invoke(): Response
    {
        $xml = CatalogCache::remember(
            CatalogCache::CATALOG,
            'sitemap_xml',
            300,
            static function (): string {
                $entry = static fn (string $loc, ?string $updatedAt = null): array => [
                    'loc' => $loc,
                    'lastmod' => $updatedAt !== null ? Carbon::parse($updatedAt)->toAtomString() : null,
                ];

                $urls = [
                    $entry(route('home')),
                    $entry(route('shop.index')),
                    $entry(route('shop.categories')),
                ];

                $categories = Category::query()
                    ->scopes('enabled')
                    ->orderBy('id')
                    ->limit(5000)
                    ->toBase()
                    ->get(['slug', 'updated_at']);

                foreach ($categories as $category) {
                    $urls[] = $entry(route('shop.category', $category->slug), $category->updated_at);
                }

                $remaining = max(0, self::MAX_URLS - count($urls));
                // The publish scope compares dates only; a product scheduled for later today is still a 404.
                $products = Product::query()
                    ->scopes('publish')
                    ->where('published_at', '<=', now())
                    ->orderBy('id')
                    ->limit($remaining)
                    ->toBase()
                    ->get(['slug', 'updated_at']);

                foreach ($products as $product) {
                    $urls[] = $entry(route('shop.product', $product->slug), $product->updated_at);
                }

                return '<?xml version="1.0" encoding="UTF-8"?>'."\n".view('sitemap', ['urls' => $urls])->render();
            },
        );

        return response($xml)
            ->header('Content-Type', 'application/xml; charset=UTF-8')
            ->header('Cache-Control', 'public, max-age=300');
    }
}
