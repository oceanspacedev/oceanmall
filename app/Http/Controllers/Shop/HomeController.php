<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Collection;
use App\Models\Product;
use App\Support\CatalogCache;
use App\Support\StorefrontSeo;
use Inertia\Inertia;
use Inertia\Response;

final class HomeController extends Controller
{
    public function __invoke(): Response
    {
        $currency = current_currency();

        $props = CatalogCache::remember(
            CatalogCache::CATALOG,
            'web_home.'.$currency,
            60,
            static function () use ($currency): array {
                $currencyId = Product::currencyIdFor($currency);

                $latestProducts = Product::query()
                    ->select('id', 'name', 'slug', 'brand_id', 'published_at')
                    ->with(['media', 'brand:id,name,slug'])
                    ->withCurrentPrices()
                    ->scopes('publish')
                    ->orderByDesc('published_at')
                    ->orderByDesc('id')
                    ->limit(10)
                    ->get();
                Product::prepareCardsForStorefront($latestProducts);

                $featuredProducts = Product::query()
                    ->select('id', 'name', 'slug', 'brand_id', 'updated_at')
                    ->with(['media', 'brand:id,name,slug'])
                    ->withCurrentPrices()
                    ->where('featured', true)
                    ->scopes('publish')
                    ->orderByDesc('updated_at')
                    ->orderByDesc('id')
                    ->limit(10)
                    ->get();
                Product::prepareCardsForStorefront($featuredProducts);

                $promoProducts = Product::query()
                    ->select('id', 'name', 'slug', 'brand_id')
                    ->with(['media', 'brand:id,name,slug'])
                    ->withCurrentPrices()
                    ->scopes('publish')
                    ->whereHas(
                        'prices',
                        static fn ($q) => $q
                            ->when(
                                $currencyId !== null,
                                static fn ($inner) => $inner->where('currency_id', $currencyId),
                                static fn ($inner) => $inner->whereRelation('currency', 'code', $currency),
                            )
                            ->whereNotNull('compare_amount')
                            ->whereColumn('compare_amount', '>', 'amount'),
                    )
                    ->latest()
                    ->limit(10)
                    ->get();
                Product::prepareCardsForStorefront($promoProducts);

                $featuredCollections = Collection::query()
                    ->scopes('published')
                    ->has('products')
                    ->withCount('products')
                    ->with('media')
                    ->orderByRaw("CASE slug
                        WHEN 'sales-promotions' THEN 0
                        WHEN 'featured-products' THEN 1
                        WHEN 'new-arrivals' THEN 2
                        WHEN 'best-sellers' THEN 3
                        WHEN 'premium' THEN 4
                        ELSE 10
                    END")
                    ->orderByDesc('products_count')
                    ->limit(6)
                    ->get();

                $categories = Category::query()
                    ->scopes('enabled')
                    ->whereNull('parent_id')
                    ->whereHas('products', fn ($q) => $q->scopes('publish'))
                    ->with('media')
                    ->orderBy('position')
                    ->limit(8)
                    ->get();

                $brands = Brand::query()
                    ->scopes('enabled')
                    ->whereHas('products', fn ($q) => $q->scopes('publish'))
                    ->with('media')
                    ->withCount(['products' => fn ($q) => $q->scopes('publish')])
                    ->orderBy('position')
                    ->limit(12)
                    ->get(['id', 'name', 'slug']);

                return [
                    'latestProducts' => $latestProducts->toArray(),
                    'featuredProducts' => $featuredProducts->toArray(),
                    'promoProducts' => $promoProducts->toArray(),
                    'featuredCollections' => $featuredCollections->toArray(),
                    'categories' => $categories->toArray(),
                    'brands' => $brands->toArray(),
                ];
            },
        );

        return Inertia::render('shop/home', $props)->withViewData(['seo' => StorefrontSeo::home()]);
    }
}
