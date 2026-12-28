<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use App\Models\Product;
use App\Models\User;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Shopper\Livewire\Pages\Reviews\Index;

/**
 * Shopper searched and sorted the reviews by a "full_name" no table has and sorted by the product
 * through a relation the database cannot join: every search and two of the headers answered 500.
 */
class ReviewIndex extends Index
{
    public function table(Table $table): Table
    {
        $configured = parent::table($table);

        $customer = $configured->getColumn('author.full_name');
        if ($customer instanceof TextColumn) {
            $customer
                ->wrap()
                ->extraCellAttributes(['class' => 'min-w-44'])
                ->searchable(query: static fn (Builder $query, string $search): Builder => $query->whereIn('author_id', User::query()
                    ->whereLike('first_name', "%{$search}%")
                    ->orWhereLike('last_name', "%{$search}%")
                    ->orWhereLike('email', "%{$search}%")
                    ->select('id')))
                ->sortable(query: static fn (Builder $query, string $direction): Builder => $query->orderBy(
                    User::query()->select('first_name')->whereColumn('users.id', $query->qualifyColumn('author_id')),
                    $direction,
                ));
        }

        $product = $configured->getColumn('reviewrateable.name');
        if ($product instanceof TextColumn) {
            $products = (new Product)->getTable();

            $product
                ->wrap()
                ->extraCellAttributes(['class' => 'min-w-44'])
                ->searchable(query: static fn (Builder $query, string $search): Builder => $query->whereIn('reviewrateable_id', Product::query()
                    ->whereLike('name', "%{$search}%")
                    ->select('id')))
                ->sortable(query: static fn (Builder $query, string $direction): Builder => $query->orderBy(
                    Product::query()->select('name')->whereColumn("{$products}.id", $query->qualifyColumn('reviewrateable_id')),
                    $direction,
                ));
        }

        $review = $configured->getColumn('content');
        if ($review instanceof TextColumn) {
            $review->wrap()->extraCellAttributes(['class' => 'min-w-44']);
        }

        return $configured;
    }
}
