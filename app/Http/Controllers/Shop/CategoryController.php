<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Support\CatalogCache;
use App\Support\CatalogPage;
use App\Support\StorefrontSeo;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class CategoryController extends Controller
{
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

        $page = new CatalogPage($request, $category);
        $products = $page->products();

        return Inertia::render('shop/category', [
            'category' => $category->load('media'),
            'products' => $products,
            'filters' => ['sort' => $page->sort],
        ])->withViewData(['seo' => StorefrontSeo::category($category, $products->currentPage())]);
    }
}
