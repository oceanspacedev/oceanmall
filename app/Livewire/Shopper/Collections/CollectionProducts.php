<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Collections;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Shopper\Core\Enum\ProductType;

/** Shopper prints the stored codes of the product types ("variant", "standard"); staff read their names. */
class CollectionProducts extends \Shopper\Livewire\Components\Collection\CollectionProducts
{
    public function table(Table $table): Table
    {
        $configured = parent::table($table);

        $type = $configured->getColumn('type');
        if ($type instanceof TextColumn) {
            $type->color('gray')->formatStateUsing(static function (mixed $state): string {
                $case = $state instanceof ProductType ? $state : ProductType::tryFrom((string) $state);

                return $case?->getLabel() ?? (string) $state;
            });
        }

        return $configured;
    }
}
