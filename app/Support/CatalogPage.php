<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

final readonly class CatalogPage
{
    private const int MAX_CATALOG_PAGE = 500;

    private const int MAX_CACHED_PAGE = 10;

    private bool $cacheable;

    private int $page;

    private int $perPage;

    private int $categoryId;

    private int $brandId;

    /** The ?category= / ?brand= value the page shows as selected (a slug). */
    private ?string $categoryRef;

    private ?string $brandRef;

    private bool $featured;

    private bool $promo;

    private string $search;

    public string $sort;

    /** @param array{categories?: list<array{id: int}>, brands?: list<array{id: int}>} $choices */
    public function __construct(Request $request, ?Category $category = null, array $choices = [])
    {
        $sort = (string) $request->string('sort', 'latest');
        $this->sort = in_array($sort, ['latest', 'name', 'price_asc', 'price_desc'], true) ? $sort : 'latest';
        $this->page = min(max(1, $request->integer('page', 1)), self::MAX_CATALOG_PAGE);
        $this->perPage = $category ? 12 : 20;
        $categoryFilter = CatalogFilter::of($category ? null : $request->query('category'), Category::class);
        $brandFilter = CatalogFilter::of($category ? null : $request->query('brand'), Brand::class);
        $this->categoryId = $category?->id ?? $categoryFilter->id;
        $this->categoryRef = $categoryFilter->ref;
        $this->brandId = $brandFilter->id;
        $this->brandRef = $brandFilter->ref;
        $this->featured = ! $category && $request->boolean('featured');
        $this->promo = ! $category && $request->boolean('promo');
        $this->search = $category ? '' : mb_substr(trim((string) $request->string('search', '')), 0, 100);

        // Route binding bounds a category page. Only known filter IDs can key a shop page.
        $this->cacheable = $this->page <= self::MAX_CACHED_PAGE && $this->search === ''
            && ($category || ! $this->categoryId || in_array($this->categoryId, array_column($choices['categories'] ?? [], 'id'), true))
            && (! $this->brandId || in_array($this->brandId, array_column($choices['brands'] ?? [], 'id'), true));
    }

    public function filters(): array
    {
        return [
            'search' => $this->search,
            'category' => $this->categoryRef,
            'brand' => $this->brandRef,
            'featured' => $this->featured,
            'promo' => $this->promo,
            'sort' => $this->sort,
        ];
    }

    public function products(): LengthAwarePaginator
    {
        if ($this->cacheable) {
            $key = implode('.', [
                'web_cards', current_currency(), $this->perPage, $this->sort, $this->page,
                $this->categoryId, $this->brandId, (int) $this->featured, (int) $this->promo,
            ]);
            $data = CatalogCache::remember(CatalogCache::CATALOG, $key, 60, $this->load(...));
        } else {
            $data = $this->load();
        }

        return (new LengthAwarePaginator(
            $data['items'], $data['total'], $this->perPage, $this->page,
            ['path' => LengthAwarePaginator::resolveCurrentPath()],
        ))->withQueryString();
    }

    /** @return array{items: array, total: int} */
    private function load(): array
    {
        $query = Product::query()
            ->select('id', 'name', 'slug', 'brand_id', 'featured', 'published_at', 'created_at', 'updated_at')
            ->scopes('publish')
            ->with(['media', 'brand:id,name,slug'])
            ->withCurrentPrices();

        if ($this->search !== '') {
            // Explicit ESCAPE (SQLite has no default one) and lower() on both
            // sides (LIKE is case-sensitive on PostgreSQL).
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($this->search));
            $query->whereRaw("lower(name) like ? escape '!'", ["%{$escaped}%"]);
        }

        if ($this->categoryId) {
            $query->whereHas('categories', fn ($q) => $q->where('id', $this->categoryId));
        }

        if ($this->brandId) {
            $query->where('brand_id', $this->brandId);
        }

        if ($this->featured) {
            $query->where('featured', true);
        }

        if ($this->promo) {
            $currency = current_currency();
            $currencyId = Product::currencyIdFor($currency);
            $discounted = static fn ($q) => $q
                ->when(
                    $currencyId !== null,
                    static fn ($inner) => $inner->where('currency_id', $currencyId),
                    static fn ($inner) => $inner->whereRelation('currency', 'code', $currency),
                )
                ->whereNotNull('compare_amount')
                ->whereColumn('compare_amount', '>', 'amount');

            $query->where(static fn ($q) => $q
                ->whereHas('prices', $discounted)
                ->orWhereHas('variants', static fn ($variants) => $variants->whereHas('prices', $discounted)));
        }

        $products = Product::applyCatalogSort($query, $this->sort)
            ->paginate($this->perPage, ['*'], 'page', $this->page);
        Product::prepareCardsForStorefront($products->getCollection());

        return ['items' => $products->getCollection()->toArray(), 'total' => $products->total()];
    }
}
