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
use App\Support\BuyerBundleItems;
use App\Support\CatalogCache;
use App\Support\CatalogPage;
use App\Support\StorefrontSeo;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Shopper\Core\Models\InventoryHistory;

final class ProductController extends Controller
{
    public function index(Request $request): Response
    {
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

        $page = new CatalogPage($request, choices: $filters);
        $products = $page->products();

        return Inertia::render('shop/index', [
            'products' => $products,
            'categories' => $filters['categories'],
            'brands' => $filters['brands'],
            'filters' => $page->filters(),
        ])->withViewData(['seo' => StorefrontSeo::catalog($products->currentPage())]);
    }

    public function show(Product $product): Response
    {
        abort_unless($product->isPublished(), 404);

        $currencyCode = current_currency();
        $data = CatalogCache::remember(
            CatalogCache::CATALOG,
            "web_product.{$product->id}.{$currencyCode}",
            60,
            fn (): array => $this->productData($product, $currencyCode),
        );

        $item = $data['product'];
        $variantOptions = $data['variantOptions'];
        $variants = $item['variants'];
        // Match Shopper's loadCurrentStock without hydrating the variants on a cache hit.
        $stock = InventoryHistory::query()
            ->selectRaw('stockable_id, SUM(quantity) as aggregate')
            ->where('stockable_type', $variants ? (new ProductVariant)->getMorphClass() : $product->getMorphClass())
            ->whereIn('stockable_id', $variants ? array_column($variants, 'id') : [$product->id])
            ->where('created_at', '<=', now())
            ->groupBy('stockable_id')
            ->pluck('aggregate', 'stockable_id')
            ->map(static fn ($quantity): int => (int) $quantity)
            ->all();

        if ($variants) {
            foreach ($variants as $index => $variant) {
                $quantity = $stock[$variant['id']] ?? 0;
                $item['variants'][$index]['stock'] = $quantity;
                $item['variants'][$index]['real_stock'] = $quantity;
            }

            if ($variantOptions !== null) {
                $variantOptions = resolve(BuildVariantOptions::class)->withStock($variantOptions, $stock);
            }
        } else {
            $item['stock'] = $stock[$product->id] ?? 0;
            $item['real_stock'] = $item['stock'];
        }

        $user = request()->user();
        $purchased = resolve(CustomerPurchasedProduct::class);
        $canReview = $user !== null
            && $purchased->handle($user, $product)
            && ! $purchased->alreadyReviewed($user, $product);

        return Inertia::render('shop/product', [
            'product' => $item,
            'variantOptions' => $variantOptions,
            'reviews' => $data['reviews'],
            'canReview' => $canReview,
        ])->withViewData(['seo' => StorefrontSeo::product($item, $data['seo'])]);
    }

    /** @return array{product: array, variantOptions: ?array, reviews: array, seo: array} */
    private function productData(Product $product, string $currencyCode): array
    {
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

        if (filled($product->description)) {
            $product->setAttribute(
                'description',
                str($product->description)->sanitizeHtml()->toString(),
            );
        }

        $item = $product->toArray();
        $bundles = BuyerBundleItems::ofProduct($product);
        $item['bundle_items'] = $bundles['product'];
        foreach ($item['variants'] as $index => $variant) {
            $item['variants'][$index]['bundle_items'] = $bundles['variants'][$variant['id']] ?? null;
        }

        return [
            'product' => $item,
            'variantOptions' => $product->variants->isNotEmpty() && $product->canUseVariants()
                ? resolve(BuildVariantOptions::class)->structure($product)
                : null,
            'seo' => StorefrontSeo::productFacts($product),
            'reviews' => $this->approvedReviews($product),
        ];
    }

    private function approvedReviews(Product $product): array
    {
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
                ])->all()
            : [];

        return [
            'items' => $reviews,
            'averageRating' => $totalCount > 0 ? round($ratingSum / $totalCount, 1) : 0.0,
            'totalCount' => $totalCount,
            'breakdown' => $breakdown,
        ];
    }

    private static function reviewerName(?string $firstName, ?string $lastName): string
    {
        $first = trim((string) $firstName);
        $initial = mb_strtoupper(mb_substr(trim((string) $lastName), 0, 1));
        $name = trim($first.($initial !== '' ? ' '.$initial.'.' : ''));

        return $name !== '' ? $name : 'Pembeli';
    }
}
