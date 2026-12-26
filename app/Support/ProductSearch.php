<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a typed text finds, the same on the search page, /shop and in the app: every word must stand
 * in the product's name, SKU, brand or a category, in any order. "magsafe case" finds "Case MagSafe".
 *
 * LIKE names its escape character (SQLite has no default one) and lowers both sides (LIKE is
 * case-sensitive on PostgreSQL).
 */
final class ProductSearch
{
    /** Each word costs a scan: of a pasted title the first ones decide. */
    private const int MAX_WORDS = 8;

    /** @param Builder<Product> $query */
    public static function apply(Builder $query, string $text): void
    {
        foreach (self::words($text) as $word) {
            $pattern = self::pattern($word);
            $named = static fn (Builder $related): Builder => $related->whereRaw("lower(name) like ? escape '!'", [$pattern]);

            $query->where(static fn (Builder $any): Builder => $any
                ->whereRaw("lower(name) like ? escape '!'", [$pattern])
                ->orWhereRaw("lower(sku) like ? escape '!'", [$pattern])
                ->orWhereHas('brand', $named)
                ->orWhereHas('categories', $named));
        }
    }

    /**
     * The text as typed in the name first, then every word in the name, then the rest.
     *
     * @param  Builder<Product>  $query
     */
    public static function closestFirst(Builder $query, string $text): void
    {
        $name = 'lower('.shopper_table('products').'.name)';
        $words = array_map(self::pattern(...), self::words($text));
        $every = implode(' and ', array_fill(0, count($words), "{$name} like ? escape '!'"));

        $query->orderByRaw(
            "case when {$name} like ? escape '!' then 0 when {$every} then 1 else 2 end",
            [self::pattern(mb_strtolower($text)), ...$words],
        );
    }

    /** @return non-empty-list<string> */
    private static function words(string $text): array
    {
        $words = preg_split('/[\s,;]+/u', mb_strtolower(trim($text)), -1, PREG_SPLIT_NO_EMPTY) ?: [mb_strtolower($text)];

        return array_slice(array_values(array_unique($words)), 0, self::MAX_WORDS);
    }

    private static function pattern(string $text): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text).'%';
    }
}
