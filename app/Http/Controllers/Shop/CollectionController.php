<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\Collection;
use App\Models\Product;
use App\Support\RequestText;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class CollectionController extends Controller
{
    public function show(Request $request, Collection $collection): Response
    {
        abort_unless(
            $collection->published_at !== null
                && $collection->published_at->lte(now()),
            404,
        );

        $sort = RequestText::of($request, 'sort', 'latest');
        $allowedSorts = ['latest', 'name', 'price_asc', 'price_desc'];
        if (! in_array($sort, $allowedSorts, true)) {
            $sort = 'latest';
        }

        $productsTable = shopper_table('products');
        $query = $collection->products()
            ->select("{$productsTable}.id", "{$productsTable}.name", "{$productsTable}.slug", "{$productsTable}.brand_id", "{$productsTable}.featured", "{$productsTable}.published_at", "{$productsTable}.created_at", "{$productsTable}.updated_at")
            ->scopes('publish')
            ->with(['media', 'brand:id,name,slug'])
            ->withCurrentPrices();

        $query = Product::applyCatalogSort($query, $sort);
        $pageNumber = min(max(1, $request->integer('page', 1)), 500);
        $products = $query->paginate(12, ['*'], 'page', $pageNumber)->withQueryString();
        Product::prepareCardsForStorefront($products->getCollection());

        return Inertia::render('shop/collection', [
            'collection' => $collection->load('media'),
            'products' => $products,
            'filters' => ['sort' => $sort],
        ]);
    }
}
