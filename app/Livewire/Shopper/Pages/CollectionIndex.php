<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Shopper\Core\Models\Contracts\Collection;
use Shopper\Livewire\Pages\Collection\Index;

/** A collection staff fill by hand has no condition: "-", where Shopper wrote "N/A". */
class CollectionIndex extends Index
{
    public function table(Table $table): Table
    {
        $configured = parent::table($table);

        $condition = $configured->getColumn('id');
        if ($condition instanceof TextColumn) {
            $condition->formatStateUsing(static fn (Collection $record): string => $record->rules->isEmpty() ? '-' : ucfirst((string) $record->firstRule()));
        }

        return $configured;
    }
}
