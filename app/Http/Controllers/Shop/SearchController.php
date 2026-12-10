<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class SearchController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $query = trim((string) $request->string('q', ''));
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($query));
        $pattern = "%{$escaped}%";

        $products = mb_strlen($query) < 2
            ? null
            : Product::query()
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
                ->with(['media', 'brand'])
                ->withCurrentPrices()
                ->paginate(12)
                ->withQueryString();

        return Inertia::render('shop/search', [
            'query' => $query,
            'products' => $products,
        ]);
    }
}
