<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use Filament\Actions\BulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Shopper\Core\Models\Contracts\Order;
use Shopper\Livewire\Pages\Order\Index;

class OrderIndex extends Index
{
    public function table(Table $table): Table
    {
        $configured = parent::table($table);

        $statusColumn = $configured->getColumn('status');
        if ($statusColumn instanceof ViewColumn) {
            $statusColumn
                ->view('shopper.livewire.tables.cells.orders.status')
                ->extraCellAttributes(['class' => 'whitespace-nowrap', 'style' => 'min-width: 12rem;']);
        }

        $totalColumn = $configured->getColumn('total');
        if ($totalColumn instanceof TextColumn) {
            $totalColumn
                ->state(fn (Order $record): string => shopper_money_format(
                    amount: $record->price_amount !== null ? (int) $record->price_amount : $record->total(),
                    currency: $record->currency_code,
                ))
                ->extraCellAttributes(['class' => 'whitespace-nowrap']);
        }

        return $configured
            ->pushColumns([
                TextColumn::make('invoice_number')
                    ->label('No. Invoice')
                    ->placeholder('-')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('paid_at')
                    ->label('Dibayar')
                    ->dateTime('d M Y H:i')
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable()
                    ->toggledHiddenByDefault(),
            ])
            ->toolbarActions([
                BulkAction::make('print_pick_list')
                    ->label('Cetak Pick List')
                    ->authorize('print-shipment-label')
                    ->action(function (Collection $records): void {
                        $ids = $records->pluck('id')->implode(',');
                        $this->redirect(route('shopper.orders.warehouse.pick-list', ['orders' => $ids, 'download' => 1]));
                    }),
                BulkAction::make('print_bulk_labels')
                    ->label('Cetak Label Massal')
                    ->authorize('print-shipment-label')
                    ->action(function (Collection $records): void {
                        $ids = $records->pluck('id')->implode(',');
                        $this->redirect(route('shopper.orders.warehouse.bulk-labels', ['orders' => $ids, 'download' => 1]));
                    }),
            ]);
    }
}
