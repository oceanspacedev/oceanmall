<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Support\RequestText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class SearchController extends Controller
{
    public function __invoke(Request $request): Response
    {
        // A product title pasted from a marketplace is longer than any of ours: its start is what is searched.
        $query = trim(mb_substr(trim(RequestText::of($request, 'q')), 0, 100));
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($query));
        $pattern = "%{$escaped}%";
        $productsTable = shopper_table('products');

        $pageNumber = min(max(1, $request->integer('page', 1)), 500);
        $products = mb_strlen($query) < 2
            ? null
            : Product::query()
                ->select("{$productsTable}.id", "{$productsTable}.name", "{$productsTable}.slug", "{$productsTable}.brand_id", "{$productsTable}.featured", "{$productsTable}.published_at", "{$productsTable}.created_at", "{$productsTable}.updated_at")
                ->scopes('publish')
                ->where(function (Builder $sub) use ($pattern): void {
                    $sub->whereRaw("lower(name) like ? escape '!'", [$pattern])
                        ->orWhereRaw("lower(sku) like ? escape '!'", [$pattern])
                        ->orWhereHas('brand', static function (Builder $brand) use ($pattern): void {
                            $brand->whereRaw("lower(name) like ? escape '!'", [$pattern]);
                        })
                        ->orWhereHas('categories', static function (Builder $category) use ($pattern): void {
                            $category->whereRaw("lower(name) like ? escape '!'", [$pattern]);
                        });
                })
                // Name matches before SKU, brand and category matches, then A–Z, then id so
                // pages never repeat or skip a product.
                ->orderByRaw("case when lower({$productsTable}.name) like ? escape '!' then 0 else 1 end", [$pattern])
                ->orderBy("{$productsTable}.name")
                ->orderBy("{$productsTable}.id")
                ->with(['media', 'brand:id,name,slug'])
                ->withCurrentPrices()
                ->paginate(12, ['*'], 'page', $pageNumber)
                ->withQueryString();

        if ($products !== null) {
            Product::prepareCardsForStorefront($products->getCollection());
        }

        return Inertia::render('shop/search', [
            'query' => $query,
            'products' => $products,
        ]);
    }
}
