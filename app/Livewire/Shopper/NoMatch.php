<?php

declare(strict_types=1);

namespace App\Livewire\Shopper;

use Closure;
use Filament\Tables\Contracts\HasTable;

/** A search without a match is not a table without data: the empty table says which of the two it is. */
final class NoMatch
{
    public static function heading(string $withoutData): Closure
    {
        return static fn (HasTable $livewire): string => self::searched($livewire) ? __('filament-tables::table.empty.heading') : $withoutData;
    }

    public static function description(string $withoutData): Closure
    {
        return static fn (HasTable $livewire): string => self::searched($livewire) ? 'Ubah kata pencarian atau filternya.' : $withoutData;
    }

    private static function searched(HasTable $livewire): bool
    {
        return $livewire->hasTableSearch() || $livewire->getTable()->getActiveFiltersCount() > 0;
    }
}
