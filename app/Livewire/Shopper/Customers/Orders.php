<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Customers;

use App\Livewire\Shopper\Pages\OrderIndex;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Table;
use Shopper\Core\Models\Contracts\Order;
use Shopper\Livewire\Components\Customers\Orders as ShopperOrders;

/**
 * The customer page's order tab shows the same total as the order list:
 * what the buyer was charged, freight included. Shopper summed the items only.
 */
class Orders extends ShopperOrders
{
    public function table(Table $table): Table
    {
        $configured = parent::table($table);

        $total = $configured->getColumn('total');
        if ($total instanceof TextColumn) {
            $total->state(static fn (Order $record): string => shopper_money_format(
                amount: OrderIndex::amountOf($record),
                currency: $record->currency_code,
            ))->extraCellAttributes(['class' => 'whitespace-nowrap']);
        }

        $status = $configured->getColumn('status');
        if ($status instanceof ViewColumn) {
            $status
                ->view('shopper.livewire.tables.cells.orders.status')
                ->extraCellAttributes(['class' => 'whitespace-nowrap', 'style' => 'min-width: 12rem;']);
        }

        // On a phone the row keeps what staff look for first: number, status, total.
        foreach (['created_at', 'id'] as $name) {
            $configured->getColumn($name)?->visibleFrom('md');
        }

        return $configured;
    }
}
