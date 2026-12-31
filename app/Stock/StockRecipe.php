<?php

declare(strict_types=1);

namespace App\Stock;

use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The stock one sold unit of a SKU takes: a plain SKU takes one of itself, a
 * bundle the units of its components. Callers do the same arithmetic for
 * both; only the rows a movement writes differ (StockMovements).
 */
final readonly class StockRecipe
{
    /**
     * @param  string  $sku  "type:id" of the SKU sold
     * @param  non-empty-array<string, int>  $units  "type:id" of each stock unit => units one sold unit takes (at least 1)
     * @param  bool  $bundle  Whether the units are the components of a bundle (a component of quantity 1 included)
     */
    private function __construct(
        public string $sku,
        public array $units,
        public bool $bundle,
    ) {}

    public static function plain(string $type, int $id): self
    {
        $key = self::key($type, $id);

        return new self($key, [$key => 1], false);
    }

    /**
     * @param  array<string, int>  $components  "type:id" => units in one bundle; empty = the SKU is plain
     */
    public static function of(string $type, int $id, array $components): self
    {
        $components = array_filter($components, static fn (int $quantity): bool => $quantity > 0);

        if ($components === []) {
            return self::plain($type, $id);
        }

        ksort($components);

        return new self(self::key($type, $id), $components, true);
    }

    /**
     * "type:id" with the type's morph alias: an older row or an import may
     * name the SKU by its class, and it is the same SKU.
     */
    public static function key(string $type, int $id): string
    {
        return Relation::getMorphAlias($type).':'.$id;
    }

    /**
     * Sold units the stock allows: the fewest any unit allows.
     *
     * @param  callable(string): int  $stockOfUnit  The stock of a unit ("type:id")
     */
    public function available(callable $stockOfUnit): int
    {
        $available = null;

        foreach ($this->units as $unit => $quantity) {
            $allows = intdiv(max(0, $stockOfUnit($unit)), $quantity);
            $available = $available === null ? $allows : min($available, $allows);
        }

        return (int) $available;
    }

    /**
     * What $sold units take of each unit.
     *
     * @return array<string, int> "type:id" => units
     */
    public function take(int $sold): array
    {
        return array_map(static fn (int $quantity): int => $quantity * $sold, $this->units);
    }

    public function equals(self $other): bool
    {
        return $this->sku === $other->sku && $this->bundle === $other->bundle && $this->units === $other->units;
    }

    /**
     * @return array{0: string, 1: int} morph alias and id
     */
    public static function split(string $key): array
    {
        [$type, $id] = explode(':', $key, 2);

        return [$type, (int) $id];
    }
}
