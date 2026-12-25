<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use App\Models\User;
use Filament\Tables\Columns\TextColumn;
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

        return $configured
            ->pushColumns([
                TextColumn::make('account_status')
                    ->label('Status')
                    ->badge()
                    ->state(static fn (User $record): string => $record->isSuspended() ? 'Ditangguhkan' : 'Aktif')
                    ->color(static fn (string $state): string => $state === 'Aktif' ? 'success' : 'danger'),
            ])
            ->pushFilters([
                TernaryFilter::make('suspended_at')
                    ->label('Ditangguhkan')
                    ->nullable(),
            ]);
    }
}
