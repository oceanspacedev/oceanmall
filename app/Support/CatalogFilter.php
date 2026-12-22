<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * A ?brand= or ?category= value of the catalog (web /shop and the app's
 * catalog/products): a slug, or the id links from before slugs carry. A slug
 * wins over an id when both name a row.
 */
final readonly class CatalogFilter
{
    /** No row has this id: a value that names no row lists nothing. */
    public const int UNKNOWN = -1;

    /**
     * @param  int  $id  0 = no filter, UNKNOWN = names no row, else the row's id
     * @param  string|null  $ref  the row's slug (its id when it has none), or the value as sent
     */
    private function __construct(public int $id, public ?string $ref) {}

    /** @param class-string<Model> $model */
    public static function of(mixed $value, string $model): self
    {
        if ($value === null || $value === '') {
            return new self(0, null);
        }

        // Bytes that are no UTF-8 break the page's JSON, and PostgreSQL refuses them and NUL.
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            return new self(self::UNKNOWN, null);
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $row = $model::query()->where('slug', $value)->first(['id', 'slug'])
            ?? ($id === false ? null : $model::query()->whereKey($id)->first(['id', 'slug']));

        if ($row === null) {
            return new self(self::UNKNOWN, $value);
        }

        return new self((int) $row->getKey(), filled($row->slug) ? (string) $row->slug : (string) $row->getKey());
    }
}
