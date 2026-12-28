<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\QueryBuilder;
use Filament\Tables\Filters\QueryBuilder\Constraints\BooleanConstraint;
use Filament\Tables\Filters\QueryBuilder\Constraints\DateConstraint;
use Filament\Tables\Filters\QueryBuilder\Constraints\SelectConstraint;
use Filament\Tables\Filters\QueryBuilder\Constraints\TextConstraint;
use Filament\Tables\Table;
use Shopper\Core\Enum\ProductType;
use Shopper\Livewire\Pages\Product\Index;

/** Shopper's product list, narrow enough for a laptop and with its filter in Indonesian. */
class ProductIndex extends Index
{
    public function table(Table $table): Table
    {
        $configured = parent::table($table);

        $name = $configured->getColumn('name');
        if ($name instanceof TextColumn) {
            $name->wrap()->lineClamp(2)->extraCellAttributes(['style' => 'min-width: 12rem;']);
        }

        $configured->getColumn('published_at')?->toggledHiddenByDefault();

        // On a phone the row keeps the picture, the name and the stock.
        foreach (['type', 'sku', 'brand.name', 'is_visible', 'published_at'] as $column) {
            $configured->getColumn($column)?->visibleFrom('md');
        }

        $filter = $configured->getFilter('queryBuilder');
        if ($filter instanceof QueryBuilder) {
            $filter->constraints([
                TextConstraint::make('name')->label(__('shopper::forms.label.name')),
                SelectConstraint::make('type')
                    ->label(__('shopper::forms.label.type'))
                    ->options(ProductType::options())
                    ->multiple(),
                BooleanConstraint::make('is_visible')->label(__('shopper::forms.label.availability')),
                DateConstraint::make('published_at')->label(__('shopper::forms.label.published_at')),
            ]);
        }

        return $configured;
    }
}
