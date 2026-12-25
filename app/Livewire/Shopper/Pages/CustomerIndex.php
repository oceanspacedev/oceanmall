<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Shopper\Livewire\Pages\Customers\Index;

/**
 * "Pesanan Dibuat" counts every order the customer placed, as the order list
 * lists them. Shopper counted only paid orders in Processing or Completed, so a
 * customer whose orders were all cancelled or still unpaid read 0.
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

        return $configured;
    }
}
