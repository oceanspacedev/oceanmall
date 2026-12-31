<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\InteractsWithStorefrontMedia;
use App\Stock\HasBundleStock;
use App\Support\CatalogCache;
use App\Support\SoldOut;
use App\Traits\HasProductPricing;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute as LaravelAttribute;
use Illuminate\Database\Eloquent\Relations\Relation;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Price;
use Shopper\Models\Product as Model;

final class Product extends Model
{
    use HasBundleStock;
    use HasProductPricing;
    use InteractsWithStorefrontMedia;

    /**
     * Resolve a currency code's primary key once (cached outside unit tests)
     * so price eager-loads and catalog sorts hit the `(priceable_type,
     * priceable_id, currency_id)` index directly instead of running a
     * correlated `EXISTS (SELECT * FROM sh_currencies ...)` subquery.
     */
    public static function currencyIdFor(?string $code = null): ?int
    {
        $code = strtoupper(trim((string) ($code ?? current_currency())));
        if ($code === '') {
            return null;
        }

        return CatalogCache::remember(
            CatalogCache::COMMERCE,
            'currency_id.'.$code,
            3600,
            static function () use ($code): ?int {
                $id = Currency::query()->where('code', $code)->value('id');

                return is_numeric($id) ? (int) $id : null;
            },
        );
    }

    /**
     * Strip `thumbnail` / `images` `$appends` from nested `brand` and
     * `variants` models on storefront product cards before Inertia serializes
     * them. Product cards only read `brand.name` and `variants.*.prices`, so
     * skipping those unused accessors eliminates hundreds of lazy `media`
     * queries per catalog page and shrinks Inertia payloads dramatically.
     * Each card also carries `sold_out`.
     *
     * @param  iterable<self>  $products
     */
    public static function prepareCardsForStorefront(iterable $products): void
    {
        $soldOut = SoldOut::among($products);

        foreach ($products as $product) {
            $product->setAttribute('sold_out', $soldOut[(int) $product->id] ?? false);

            if ($product->relationLoaded('brand') && $product->brand !== null && ! $product->brand->relationLoaded('media')) {
                $product->brand->setAppends([]);
            }

            if ($product->relationLoaded('variants')) {
                foreach ($product->variants as $variant) {
                    if (! $variant->relationLoaded('media')) {
                        $variant->setAppends([]);
                    }
                }
            }
        }
    }

    /**
     * Shopper adds the variants' stock up when the accessor is made, and
     * Eloquent makes every accessor of the class once, on the first
     * product it serializes: a page of cards read each variant's stock (a
     * bundle's recipe query among it) for a figure no page shows. Ours
     * adds up only when it is read.
     */
    protected function variantsStock(): LaravelAttribute
    {
        return LaravelAttribute::get(fn (): int => (int) $this->variants->sum(
            static fn (ProductVariant $variant): int => (int) $variant->stock,
        ));
    }

    /** @param  Builder<self>  $query */
    #[Scope]
    protected function withCurrentPrices(Builder $query): Builder
    {
        $currency = current_currency();
        $currencyId = self::currencyIdFor($currency);

        $priceConstraint = $currencyId !== null
            ? static fn ($q) => $q->where('currency_id', $currencyId)
            : static fn ($q) => $q->whereRelation('currency', 'code', $currency);

        return $query->with([
            'prices' => static fn ($q) => $priceConstraint($q)->orderBy('amount', 'asc'),
            'variants.prices' => $priceConstraint,
        ]);
    }

    /**
     * Portable catalog sorting (SQLite + PostgreSQL) across shop, category, and collection views.
     * Every order ends on the product id, so pages never repeat or skip products that tie
     * (a bulk import shares one created_at).
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>|Relation<TModel, \Illuminate\Database\Eloquent\Model, mixed>  $query
     * @return Builder<TModel>|Relation<TModel, \Illuminate\Database\Eloquent\Model, mixed>
     */
    public static function applyCatalogSort(Builder|Relation $query, string $sort): Builder|Relation
    {
        $productsTable = shopper_table('products');

        if ($sort === 'name') {
            return $query->orderBy("{$productsTable}.name")->orderBy("{$productsTable}.id");
        }

        if ($sort === 'price_asc' || $sort === 'price_desc') {
            $currencyId = self::currencyIdFor(current_currency());

            $productPrice = Price::query()
                ->select('amount')
                ->whereColumn('priceable_id', "{$productsTable}.id")
                ->where('priceable_type', (new self)->getMorphClass())
                ->when($currencyId, fn ($q) => $q->where('currency_id', $currencyId))
                ->limit(1)
                ->toBase();

            $variantPrice = Price::query()
                ->selectRaw('min(amount)')
                ->where('priceable_type', (new ProductVariant)->getMorphClass())
                ->whereIn('priceable_id', ProductVariant::query()->select('id')->whereColumn('product_id', "{$productsTable}.id"))
                ->when($currencyId, fn ($q) => $q->where('currency_id', $currencyId))
                ->toBase();

            $priceExpr = "coalesce(({$productPrice->toSql()}), ({$variantPrice->toSql()}))";
            $priceBindings = [...$productPrice->getBindings(), ...$variantPrice->getBindings()];
            $direction = $sort === 'price_asc' ? 'asc' : 'desc';
            $driver = $query->getConnection()->getDriverName();

            if ($driver === 'pgsql' || $driver === 'sqlite') {
                return $query
                    ->orderByRaw("{$priceExpr} {$direction} nulls last", $priceBindings)
                    ->orderBy("{$productsTable}.name")
                    ->orderBy("{$productsTable}.id");
            }

            return $query
                ->orderByRaw("{$priceExpr} is null", $priceBindings)
                ->orderByRaw("{$priceExpr} {$direction}", $priceBindings)
                ->orderBy("{$productsTable}.name")
                ->orderBy("{$productsTable}.id");
        }

        return $query->latest("{$productsTable}.created_at")->orderByDesc("{$productsTable}.id");
    }
}
