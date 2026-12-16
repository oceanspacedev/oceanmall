<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shop;

use App\Actions\Product\BuildVariantOptions;
use App\Actions\Product\CustomerPurchasedProduct;
use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\CatalogCache;
use App\Support\StorefrontSeo;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class ProductController extends Controller
{
    private const int MAX_CATALOG_PAGE = 500;

    public function index(Request $request): Response
    {
        $query = Product::query()
            ->select('id', 'name', 'slug', 'brand_id', 'featured', 'published_at', 'created_at', 'updated_at')
            ->scopes('publish')
            ->with(['media', 'brand:id,name,slug'])
            ->withCurrentPrices();

        $search = mb_substr(trim((string) $request->string('search', '')), 0, 100);

        if ($search !== '') {
            // Explicit ESCAPE (SQLite has no default one) and lower() on both
            // sides (LIKE is case-sensitive on PostgreSQL).
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search));
            $query->whereRaw("lower(name) like ? escape '!'", ["%{$escaped}%"]);
        }

        if ($categoryId = $request->integer('category')) {
            $query->whereHas('categories', fn ($q) => $q->where('id', $categoryId));
        }

        if ($brandId = $request->integer('brand')) {
            $query->where('brand_id', $brandId);
        }

        $featured = $request->boolean('featured');
        if ($featured) {
            $query->where('featured', true);
        }

        $promo = $request->boolean('promo');
        if ($promo) {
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

        $sort = (string) $request->string('sort', 'latest');
        $allowedSorts = ['latest', 'name', 'price_asc', 'price_desc'];
        if (! in_array($sort, $allowedSorts, true)) {
            $sort = 'latest';
        }

        $query = Product::applyCatalogSort($query, $sort);
        $pageNumber = min(max(1, $request->integer('page', 1)), self::MAX_CATALOG_PAGE);
        $products = $query->paginate(20, ['*'], 'page', $pageNumber)->withQueryString();
        Product::prepareCardsForStorefront($products->getCollection());

        $filters = CatalogCache::remember(
            CatalogCache::CATALOG,
            'shop_index_filters',
            300,
            static fn (): array => [
                'categories' => Category::query()
                    ->scopes('enabled')
                    ->whereNull('parent_id')
                    ->orderBy('position')
                    ->toBase()
                    ->get(['id', 'name', 'slug'])
                    ->map(static fn (object $c): array => [
                        'id' => (int) $c->id,
                        'name' => (string) $c->name,
                        'slug' => (string) $c->slug,
                    ])
                    ->all(),
                'brands' => Brand::query()
                    ->scopes('enabled')
                    ->whereHas('products', fn ($q) => $q->scopes('publish'))
                    ->orderBy('position')
                    ->toBase()
                    ->get(['id', 'name', 'slug'])
                    ->map(static fn (object $b): array => [
                        'id' => (int) $b->id,
                        'name' => (string) $b->name,
                        'slug' => (string) $b->slug,
                    ])
                    ->all(),
            ],
        );

        return Inertia::render('shop/index', [
            'products' => $products,
            'categories' => $filters['categories'],
            'brands' => $filters['brands'],
            'filters' => [
                'search' => $search,
                'category' => $categoryId ?: null,
                'brand' => $brandId ?: null,
                'featured' => $featured,
                'promo' => $promo,
                'sort' => $sort,
            ],
        ]);
    }

    public function show(Product $product): Response
    {
        abort_unless($product->isPublished(), 404);

        $currencyCode = current_currency();
        $currencyId = Product::currencyIdFor($currencyCode);
        $priceConstraint = $currencyId !== null
            ? static fn ($q) => $q->where('currency_id', $currencyId)
            : static fn ($q) => $q->whereRelation('currency', 'code', $currencyCode);

        $productsTable = shopper_table('products');

        $product->load([
            'brand:id,name,slug',
            'media',
            'prices' => $priceConstraint,
            // Published only: a draft related in cpanel is not public yet.
            'relatedProducts' => fn ($q) => $q
                ->select("{$productsTable}.id", "{$productsTable}.name", "{$productsTable}.slug", "{$productsTable}.brand_id")
                ->scopes('publish')
                ->with(['brand:id,name,slug', 'media'])
                ->withCurrentPrices()
                ->limit(12),
            'variants.media',
            'variants.values.attribute',
            'variants.prices' => $priceConstraint,
        ]);

        $product->brand?->setAppends([]);
        Product::prepareCardsForStorefront($product->relatedProducts);

        $variantOptions = null;

        if ($product->variants->isNotEmpty()) {
            ProductVariant::loadCurrentStock($product->variants); // @phpstan-ignore argument.type
            $product->variants->each(fn (ProductVariant $variant) => $variant->append('stock'));
            $variantOptions = $product->canUseVariants()
                ? resolve(BuildVariantOptions::class)->handle($product)
                : null;
        } else {
            $product->setAttribute('real_stock', $product->getStock());
            $product->append('stock');
        }

        if (filled($product->description)) {
            $product->setAttribute(
                'description',
                str($product->description)->sanitizeHtml()->toString(),
            );
        }

        $approvedQuery = $product->ratings()->where('approved', true);
        $breakdown = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
        $counts = (clone $approvedQuery)
            ->selectRaw('rating, COUNT(*) as aggregate')
            ->groupBy('rating')
            ->pluck('aggregate', 'rating');

        $totalCount = 0;
        $ratingSum = 0;
        foreach ($counts as $rating => $count) {
            $key = (int) $rating;
            $cnt = (int) $count;
            $totalCount += $cnt;
            $ratingSum += $key * $cnt;
            if (isset($breakdown[$key])) {
                $breakdown[$key] = $cnt;
            }
        }

        $reviews = $totalCount > 0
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
                    'author_name' => self::reviewerName(
                        $review->author?->first_name ?? null,
                        $review->author?->last_name ?? null,
                    ),
                ])
            : collect();

        $user = request()->user();
        $purchased = resolve(CustomerPurchasedProduct::class);
        $canReview = $user !== null
            && $purchased->handle($user, $product)
            && ! $purchased->alreadyReviewed($user, $product);

        return Inertia::render('shop/product', [
            'product' => $product,
            'variantOptions' => $variantOptions,
            'reviews' => [
                'items' => $reviews,
                'averageRating' => $totalCount > 0
                    ? round($ratingSum / $totalCount, 1)
                    : 0.0,
                'totalCount' => $totalCount,
                'breakdown' => $breakdown,
            ],
            'canReview' => $canReview,
        ])->withViewData(['seo' => StorefrontSeo::product($product)]);
    }

    private static function reviewerName(?string $firstName, ?string $lastName): string
    {
        $first = trim((string) $firstName);
        $initial = mb_strtoupper(mb_substr(trim((string) $lastName), 0, 1));
        $name = trim($first.($initial !== '' ? ' '.$initial.'.' : ''));

        return $name !== '' ? $name : 'Pembeli';
    }
}
