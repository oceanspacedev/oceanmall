<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Product\AddProductReviewAction;
use App\Actions\Product\BuildVariantOptions;
use App\Actions\Product\CustomerPurchasedProduct;
use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Collection;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Stock\StockLevels;
use App\Stock\StockRecipe;
use App\Stock\StockRecipes;
use App\Support\BuyerBundleItems;
use App\Support\CatalogCache;
use App\Support\CatalogFilter;
use App\Support\CustomerCatalogPresenter;
use App\Support\ProductSearch;
use App\Support\RequestText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Shopper\Core\Models\Contracts\Stockable;

final class CatalogController extends Controller
{
    private const int MAX_CATALOG_PAGE = 500;

    public function __construct(
        private readonly CustomerCatalogPresenter $presenter,
    ) {}

    public function home(): JsonResponse
    {
        $currency = current_currency();

        $data = CatalogCache::remember(
            CatalogCache::CATALOG,
            'api_home.'.$currency,
            60,
            function () use ($currency): array {
                $featured = Product::query()
                    ->select('id', 'name', 'slug', 'brand_id')
                    ->with(['media', 'brand:id,name,slug'])
                    ->withCurrentPrices()
                    ->where('featured', true)
                    ->scopes('publish')
                    ->limit(10)
                    ->get();

                $promo = Product::query()
                    ->select('id', 'name', 'slug', 'brand_id')
                    ->with(['media', 'brand:id,name,slug'])
                    ->withCurrentPrices()
                    ->scopes('publish')
                    ->where(fn (Builder $q) => $this->whereDiscounted($q, $currency))
                    ->latest()
                    ->limit(10)
                    ->get();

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
                    ->get()
                    ->map(fn (Collection $collection): array => [
                        'id' => $collection->id,
                        'name' => $collection->name,
                        'slug' => $collection->slug,
                        'thumbnail' => $collection->thumbnail ?? null,
                        'products_count' => (int) $collection->products_count,
                    ]);

                $categories = Category::query()
                    ->scopes('enabled')
                    ->whereNull('parent_id')
                    ->with('media')
                    ->orderBy('position')
                    // One past the 8 home tiles, so the app can tell there are more and show "Lainnya".
                    ->limit(9)
                    ->get()
                    ->map(fn (Category $category): array => [
                        'id' => $category->id,
                        'name' => $category->name,
                        'slug' => $category->slug,
                        'thumbnail' => $category->thumbnail ?? null,
                    ]);

                $brands = Brand::query()
                    ->scopes('enabled')
                    ->whereHas('products', fn ($q) => $q->scopes('publish'))
                    ->with('media')
                    ->withCount(['products' => fn ($q) => $q->scopes('publish')])
                    ->orderBy('position')
                    ->limit(12)
                    ->get()
                    ->map(fn (Brand $brand): array => [
                        'id' => $brand->id,
                        'name' => $brand->name,
                        'slug' => $brand->slug,
                        'thumbnail' => $brand->thumbnail ?? null,
                        'products_count' => (int) $brand->products_count,
                    ]);

                // Keep legacy keys for backward compat, add parity keys matching Web HomeController props
                return [
                    'featured_products' => $this->presenter->products($featured),
                    'promo_products' => $this->presenter->products($promo),
                    'featured_collections' => $featuredCollections->values()->all(),
                    // legacy aliases
                    'collections' => $featuredCollections->values()->all(),
                    'categories' => $categories->values()->all(),
                    'brands' => $brands->values()->all(),
                    'currency' => $currency,
                ];
            },
        );

        return response()->json(['data' => $data]);
    }

    public function products(Request $request): JsonResponse
    {
        // A slug or an id, as /shop takes them (web links open in the app with their query).
        return $this->productPage($request, CatalogFilter::of($request->query('category'), Category::class)->id);
    }

    /**
     * @param  int  $categoryId  0 = every category, CatalogFilter::UNKNOWN = none, else the category's id
     */
    private function productPage(Request $request, int $categoryId): JsonResponse
    {
        $query = Product::query()
            ->select('id', 'name', 'slug', 'brand_id', 'featured', 'published_at', 'created_at', 'updated_at')
            ->scopes('publish')
            ->with(['media', 'brand:id,name,slug'])
            ->withCurrentPrices();

        $search = mb_substr(trim(RequestText::of($request, 'search')), 0, 100);
        if ($search !== '') {
            ProductSearch::apply($query, $search);
        }

        if ($categoryId !== 0) {
            $query->whereHas('categories', fn ($q) => $q->where('id', $categoryId));
        }

        if ($brandId = CatalogFilter::of($request->query('brand'), Brand::class)->id) {
            $query->where('brand_id', $brandId);
        }

        if ($request->boolean('featured')) {
            $query->where('featured', true);
        }

        if ($request->boolean('promo')) {
            $currency = current_currency();
            $query->where(fn (Builder $q) => $this->whereDiscounted($q, $currency));
        }

        $pageNumber = min(max(1, $request->integer('page', 1)), self::MAX_CATALOG_PAGE);
        $page = Product::applyCatalogSort($query, RequestText::of($request, 'sort', 'latest'))
            ->paginate(20, ['*'], 'page', $pageNumber);

        return response()->json([
            'data' => $this->presenter->products($page->getCollection()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function product(string $slug): JsonResponse
    {
        $product = Product::query()
            ->scopes('publish')
            ->with(['media', 'brand:id,name,slug', 'variants.media', 'variants.values.attribute'])
            ->withCurrentPrices()
            ->where('slug', $slug)
            ->firstOrFail();

        $payload = $this->presenter->product($product);
        $payload['description'] = $product->description;
        $payload['allow_backorder'] = (bool) $product->allow_backorder;

        if ($product->variants->isNotEmpty()) {
            ProductVariant::loadCurrentStock($product->variants); // @phpstan-ignore argument.type
        }

        // A bundle that misses a component is not sold on backorder: nobody can get the goods.
        $incomplete = StockLevels::incomplete(StockRecipes::forModels($product->variants->isEmpty() ? [$product] : $product->variants));

        if (isset($incomplete[StockRecipe::key($product->getMorphClass(), (int) $product->id)])) {
            $payload['allow_backorder'] = false;
        }

        $bundles = BuyerBundleItems::ofProduct($product);
        $payload['bundle_items'] = $bundles['product'];
        $payload['variants'] = $product->variants->map(static function ($variant) use ($product, $bundles, $incomplete): array {
            return [
                'id' => $variant->id,
                'sku' => $variant->sku,
                'name' => $variant->name,
                'price' => $variant->prices->first()?->amount,
                'compare_price' => $variant->prices->first()?->compare_amount,
                'stock' => self::availableStock($variant),
                'allow_backorder' => (bool) ($variant->allow_backorder ?? $product->allow_backorder)
                    && ! isset($incomplete[StockRecipe::key($variant->getMorphClass(), (int) $variant->id)]),
                'bundle_items' => $bundles['variants'][$variant->id] ?? null,
                // The variant's own photo (null = none); the app swaps the gallery to it on pick.
                // Not `->thumbnail`: that falls back to the cpanel placeholder image.
                'thumbnail' => $variant->getFirstMedia(
                    (string) config('shopper.media.storage.thumbnail_collection', 'thumbnail'),
                )?->getUrl(),
            ];
        })->values()->all();
        // Null = stock is not tracked (unlimited); the app caps quantity with it.
        $payload['stock'] = $product->variants->isEmpty() ? self::availableStock($product) : null;

        try {
            $payload['options'] = resolve(BuildVariantOptions::class)->handle($product);
        } catch (\Throwable) {
            $payload['options'] = null;
        }

        $payload['reviews'] = $this->reviewsPayload($product);

        $productsTable = shopper_table('products');
        $related = $product->relatedProducts()
            ->select("{$productsTable}.id", "{$productsTable}.name", "{$productsTable}.slug", "{$productsTable}.brand_id")
            ->scopes('publish')
            ->with(['media', 'brand:id,name,slug'])
            ->withCurrentPrices()
            ->limit(12)
            ->get();
        $payload['related_products'] = $this->presenter->products($related);

        return response()->json(['data' => $payload]);
    }

    public function search(Request $request): JsonResponse
    {
        // Short queries return an empty page below, and of a pasted product title the start is searched,
        // as on the web (SearchController).
        $query = trim(mb_substr(trim(RequestText::of($request, 'q')), 0, 100));
        if (mb_strlen($query) < 2) {
            return response()->json([
                'data' => [],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 20, 'total' => 0],
            ]);
        }

        $request->merge(['search' => $query]);

        return $this->products($request);
    }

    public function category(Request $request, string $slug): JsonResponse
    {
        $category = Category::query()->scopes('enabled')->where('slug', $slug)->firstOrFail();

        // The id of the row found, never through CatalogFilter: that reads what a request sent
        // (a string, slug first), so an id put into the request listed nothing.
        $response = $this->productPage($request, (int) $category->id);
        $payload = $response->getData(true);
        $payload['category'] = [
            'id' => $category->id,
            'name' => $category->name,
            'slug' => $category->slug,
        ];

        return response()->json($payload);
    }

    public function collection(Request $request, string $slug): JsonResponse
    {
        $collection = Collection::query()
            ->scopes('published')
            ->with('media')
            ->where('slug', $slug)
            ->firstOrFail();

        $sort = RequestText::of($request, 'sort') === 'name' ? 'name' : 'latest';
        $productsTable = shopper_table('products');
        $query = $collection->products()
            ->select("{$productsTable}.id", "{$productsTable}.name", "{$productsTable}.slug", "{$productsTable}.brand_id", "{$productsTable}.featured", "{$productsTable}.published_at", "{$productsTable}.created_at", "{$productsTable}.updated_at")
            ->scopes('publish')
            ->with(['media', 'brand:id,name,slug'])
            ->withCurrentPrices();
        $pageNumber = min(max(1, $request->integer('page', 1)), self::MAX_CATALOG_PAGE);
        $page = Product::applyCatalogSort($query, $sort)->paginate(20, ['*'], 'page', $pageNumber);

        return response()->json([
            'data' => [
                'collection' => [
                    'id' => $collection->id,
                    'name' => $collection->name,
                    'slug' => $collection->slug,
                    'thumbnail' => $collection->thumbnail ?? null,
                ],
                'products' => $this->presenter->products($page->getCollection()),
            ],
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function storeReview(Request $request, string $slug): JsonResponse
    {
        $product = Product::query()->scopes('publish')->where('slug', $slug)->firstOrFail();
        $data = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'title' => ['nullable', 'string', 'max:120'],
            'content' => ['nullable', 'string', 'max:2000'],
            'is_recommended' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();
        $purchased = resolve(CustomerPurchasedProduct::class);
        if (! $purchased->handle($user, $product)) {
            return response()->json([
                'message' => 'Hanya pembeli yang sudah menerima pesanan yang dapat menulis ulasan.',
            ], 422);
        }
        $inserted = Cache::lock("review:{$product->id}:{$user->getAuthIdentifier()}", 10)
            ->block(5, static function () use ($purchased, $product, $user, $data): bool {
                if ($purchased->alreadyReviewed($user, $product)) {
                    return false;
                }

                resolve(AddProductReviewAction::class)->execute($product, [
                    'rating' => (int) $data['rating'],
                    'title' => $data['title'] ?? null,
                    'content' => $data['content'] ?? null,
                    'is_recommended' => (bool) ($data['is_recommended'] ?? ((int) $data['rating'] >= 3)),
                ], $user);

                return true;
            });

        if (! $inserted) {
            return response()->json(['message' => 'Kamu sudah menulis ulasan untuk produk ini.'], 422);
        }

        return response()->json([
            'message' => 'Ulasan terkirim dan menunggu moderasi.',
        ], 201);
    }

    private static function availableStock(object $stockable): ?int
    {
        if (! $stockable instanceof Stockable || ! $stockable->tracksInventory()) {
            return null;
        }

        // Reuse batch-preloaded `real_stock` (from ProductVariant::loadCurrentStock)
        // instead of firing a per-variant `SUM(quantity)` query on every product detail hit.
        if (method_exists($stockable, 'getAttributes') && array_key_exists('real_stock', $stockable->getAttributes())) {
            return max(0, (int) $stockable->getAttribute('real_stock'));
        }

        return max(0, $stockable->getStock());
    }

    /**
     * Discounted at product level, or (for variant products, which carry no
     * product-level price) on any variant — matching what the presenter shows.
     *
     * @param  Builder<Product>  $query
     */
    private function whereDiscounted(Builder $query, string $currency): void
    {
        $discounted = static fn ($q) => $q
            ->whereRelation('currency', 'code', $currency)
            ->whereNotNull('compare_amount')
            ->whereColumn('compare_amount', '>', 'amount');

        $query->whereHas('prices', $discounted)
            ->orWhereHas('variants', static fn ($variants) => $variants->whereHas('prices', $discounted));
    }

    /**
     * Reviews are public, guests included, so the reviewer is shown as first name plus the
     * initial of the last name ("Budi S."), never the full name.
     */
    private static function reviewerName(?string $firstName, ?string $lastName): string
    {
        $first = trim((string) $firstName);
        $initial = mb_strtoupper(mb_substr(trim((string) $lastName), 0, 1));

        $name = trim($first.($initial !== '' ? ' '.$initial.'.' : ''));

        return $name !== '' ? $name : 'Pembeli';
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewsPayload(Product $product): array
    {
        $approvedQuery = $product->ratings()->where('approved', true);
        $stats = (clone $approvedQuery)
            ->selectRaw('COUNT(*) as total_count, AVG(rating) as avg_rating')
            ->first();
        $count = (int) ($stats?->total_count ?? 0);

        $items = $count > 0
            ? (clone $approvedQuery)
                ->with('author:id,first_name,last_name')
                ->orderByDesc('rating')
                ->latest()
                ->limit(20)
                ->get()
                ->map(static fn ($review): array => [
                    'id' => $review->id,
                    'rating' => (int) $review->rating,
                    'title' => $review->title,
                    'content' => $review->content,
                    'is_recommended' => (bool) $review->is_recommended,
                    'created_at' => $review->created_at?->toIso8601String(),
                    'author_name' => self::reviewerName($review->author?->first_name ?? null, $review->author?->last_name ?? null),
                ])
                ->values()
                ->all()
            : [];

        return [
            'average' => $count > 0 ? round((float) ($stats?->avg_rating ?? 0), 1) : 0.0,
            'count' => $count,
            'items' => $items,
        ];
    }

    public function categories(): JsonResponse
    {
        $data = CatalogCache::remember(
            CatalogCache::CATALOG,
            'api_categories',
            120,
            static function (): array {
                $categories = Category::query()
                    ->scopes('enabled')
                    ->whereNull('parent_id')
                    ->with('media')
                    ->orderBy('position')
                    ->get()
                    ->map(fn (Category $c): array => [
                        'id' => $c->id,
                        'name' => $c->name,
                        'slug' => $c->slug,
                        'thumbnail' => $c->thumbnail ?? null,
                    ]);

                $brands = Brand::query()
                    ->scopes('enabled')
                    ->with('media')
                    ->orderBy('name')
                    ->get(['id', 'name', 'slug'])
                    ->toArray();

                return [
                    'categories' => $categories->values()->all(),
                    'brands' => $brands,
                ];
            },
        );

        return response()->json(['data' => $data]);
    }

    public function featured(): JsonResponse
    {
        $currency = current_currency();

        $data = CatalogCache::remember(
            CatalogCache::CATALOG,
            'api_featured.'.$currency,
            60,
            function (): array {
                $products = Product::query()
                    ->select('id', 'name', 'slug', 'brand_id')
                    ->with(['media', 'brand:id,name,slug'])
                    ->withCurrentPrices()
                    ->where('featured', true)
                    ->scopes('publish')
                    ->limit(10)
                    ->get();

                return $this->presenter->products($products);
            },
        );

        return response()->json(['data' => $data]);
    }

    public function promo(): JsonResponse
    {
        $currency = current_currency();

        $data = CatalogCache::remember(
            CatalogCache::CATALOG,
            'api_promo.'.$currency,
            60,
            function () use ($currency): array {
                $products = Product::query()
                    ->select('id', 'name', 'slug', 'brand_id')
                    ->with(['media', 'brand:id,name,slug'])
                    ->withCurrentPrices()
                    ->scopes('publish')
                    ->where(fn (Builder $q) => $this->whereDiscounted($q, $currency))
                    ->latest()
                    ->limit(10)
                    ->get();

                return $this->presenter->products($products);
            },
        );

        return response()->json(['data' => $data]);
    }

    public function brands(): JsonResponse
    {
        $data = CatalogCache::remember(
            CatalogCache::CATALOG,
            'api_brands',
            120,
            static fn (): array => Brand::query()
                ->scopes('enabled')
                ->whereHas('products', fn ($q) => $q->scopes('publish'))
                ->with('media')
                ->withCount(['products' => fn ($q) => $q->scopes('publish')])
                ->orderBy('position')
                ->limit(12)
                ->get()
                ->map(fn (Brand $b): array => [
                    'id' => $b->id,
                    'name' => $b->name,
                    'slug' => $b->slug,
                    'thumbnail' => $b->thumbnail ?? null,
                    'products_count' => (int) $b->products_count,
                ])
                ->values()
                ->all(),
        );

        return response()->json(['data' => $data]);
    }

    public function collections(): JsonResponse
    {
        $data = CatalogCache::remember(
            CatalogCache::CATALOG,
            'api_collections',
            120,
            static fn (): array => Collection::query()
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
                ->get()
                ->map(fn (Collection $collection): array => [
                    'id' => $collection->id,
                    'name' => $collection->name,
                    'slug' => $collection->slug,
                    'thumbnail' => $collection->thumbnail ?? null,
                    'products_count' => (int) $collection->products_count,
                ])
                ->values()
                ->all(),
        );

        return response()->json(['data' => $data]);
    }
}
