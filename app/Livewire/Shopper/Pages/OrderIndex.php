<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use Filament\Actions\BulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Shopper\Core\Models\Contracts\Order;
use Shopper\Livewire\Pages\Order\Index;

class OrderIndex extends Index
{
    /**
     * What the buyer was charged, freight included (`price_amount`), as every
     * cpanel order table shows it; an order without one falls back to its items.
     */
    public static function amountOf(Order $order): int|float
    {
        return $order->price_amount !== null ? (int) $order->price_amount : $order->total();
    }

    public function table(Table $table): Table
    {
        $configured = parent::table($table);

        $statusColumn = $configured->getColumn('status');
        if ($statusColumn instanceof ViewColumn) {
            $statusColumn
                ->view('shopper.livewire.tables.cells.orders.status')
                ->extraCellAttributes(['class' => 'whitespace-nowrap', 'style' => 'min-width: 12rem;']);
        }

        $customerColumn = $configured->getColumn('customer.first_name');
        if ($customerColumn instanceof TextColumn) {
            $customerColumn->searchable(query: static fn (Builder $query, string $search): Builder => $query->whereHas(
                'customer',
                static function (Builder $customer) use ($search): void {
                    foreach (preg_split('/\s+/u', mb_strtolower(trim($search)), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                        // "_" is common in an email address and any letter to LIKE.
                        $word = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word);
                        $customer->where(static fn (Builder $name): Builder => $name
                            ->whereRaw('lower(first_name) like ? escape \'!\'', ["%{$word}%"])
                            ->orWhereRaw('lower(last_name) like ? escape \'!\'', ["%{$word}%"])
                            ->orWhereRaw('lower(email) like ? escape \'!\'', ["%{$word}%"]));
                    }
                },
            ));
        }

        $totalColumn = $configured->getColumn('total');
        if ($totalColumn instanceof TextColumn) {
            $totalColumn
                ->state(fn (Order $record): string => shopper_money_format(
                    amount: self::amountOf($record),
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
