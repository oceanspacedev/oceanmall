<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use App\Models\User;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Shopper\Livewire\Pages\Customers\Index;

/**
 * "Pesanan Dibuat" counts every order the customer placed, as the order list
 * lists them. Shopper counted only paid orders in Processing or Completed, so a
 * customer whose orders were all cancelled or still unpaid read 0. The status
 * column and filter find the accounts staff suspended (CustomerShow).
 */
class CustomerIndex extends Index
{
    public function table(Table $table): Table
    {
        $configured = parent::table($table);

        $orders = $configured->getColumn('orders_count');
        if ($orders instanceof TextColumn) {
            $orders->counts('orders');
        }

        $registered = $configured->getFilter('created_at');
        if ($registered instanceof Filter) {
            $registered->schema([
                DatePicker::make('created_from')->label('Terdaftar dari'),
                DatePicker::make('created_until')->label('Terdaftar sampai'),
            ]);
        }

        // On a phone the row keeps the name and the account's status.
        foreach (['email', 'country', 'orders_count', 'created_at'] as $name) {
            $configured->getColumn($name)?->visibleFrom('md');
        }

        return $configured
            ->pushColumns([
                TextColumn::make('account_status')
                    ->label('Status')
                    ->badge()
                    ->state(static fn (User $record): string => match (true) {
                        $record->isAnonymized() => 'Dianonimkan',
                        $record->isSuspended() => 'Ditangguhkan',
                        default => 'Aktif',
                    })
                    ->color(static fn (string $state): string => match ($state) {
                        'Aktif' => 'success',
                        'Dianonimkan' => 'gray',
                        default => 'danger',
                    }),
            ])
            ->pushFilters([
                TernaryFilter::make('suspended_at')
                    ->label('Ditangguhkan')
                    ->nullable(),
            ]);
    }
}
