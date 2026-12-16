<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Support\CatalogCache;
use App\Support\StorefrontSeo;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class CategoryController extends Controller
{
    private const int MAX_CATALOG_PAGE = 500;

    public function index(): Response
    {
        $categories = CatalogCache::remember(
            CatalogCache::CATALOG,
            'web_categories_index',
            300,
            static fn (): array => Category::query()
                ->scopes('enabled')
                ->whereNull('parent_id')
                ->with('media')
                ->withCount(['products' => fn ($q) => $q->scopes('publish')])
                ->orderBy('position')
                ->get()
                ->toArray(),
        );

        return Inertia::render('shop/categories', [
            'categories' => $categories,
        ]);
    }

    public function show(Request $request, Category $category): Response
    {
        abort_unless((bool) $category->is_enabled, 404);

        $sort = (string) $request->string('sort', 'latest');
        $allowedSorts = ['latest', 'name', 'price_asc', 'price_desc'];
        if (! in_array($sort, $allowedSorts, true)) {
            $sort = 'latest';
        }

        $query = Product::query()
            ->select('id', 'name', 'slug', 'brand_id', 'featured', 'published_at', 'created_at', 'updated_at')
            ->scopes('publish')
            ->whereHas('categories', fn ($q) => $q->where('id', $category->id))
            ->with(['media', 'brand:id,name,slug'])
            ->withCurrentPrices();

        $query = Product::applyCatalogSort($query, $sort);

        $pageNumber = min(max(1, $request->integer('page', 1)), self::MAX_CATALOG_PAGE);
        $products = $query->paginate(12, ['*'], 'page', $pageNumber)->withQueryString();
        Product::prepareCardsForStorefront($products->getCollection());

        return Inertia::render('shop/category', [
            'category' => $category->load('media'),
            'products' => $products,
            'filters' => ['sort' => $sort],
        ])->withViewData(['seo' => StorefrontSeo::category($category, $products->currentPage())]);
    }
}
