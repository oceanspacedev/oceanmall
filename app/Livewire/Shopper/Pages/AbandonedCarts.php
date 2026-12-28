<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use App\Models\User;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Shopper\Cart\Models\Cart;
use Shopper\Livewire\Pages\Order\AbandonedCarts as ShopperAbandonedCarts;

/**
 * Shopper's customer filter read a "name" the customer does not have, so it had no option, and its
 * "to" date ended at the start of that day.
 */
class AbandonedCarts extends ShopperAbandonedCarts
{
    public function table(Table $table): Table
    {
        $configured = parent::table($table);

        // On a phone the row keeps who, how much and since when.
        foreach (['id', 'currency_code', 'channel.name', 'created_at'] as $name) {
            $configured->getColumn($name)?->visibleFrom('md');
        }

        $customers = $configured->getFilter('customer_id');
        if ($customers instanceof SelectFilter) {
            $customers->options(static fn (): array => User::query()
                ->whereIn('id', Cart::query()
                    ->whereNull('completed_at')
                    ->whereHas('lines')
                    ->where('updated_at', '<=', now()->subMinutes((int) config('shopper.cart.abandoned_after_minutes', 60)))
                    ->whereNotNull('customer_id')
                    ->select('customer_id'))
                ->orderBy('first_name')
                ->get()
                ->mapWithKeys(static fn (User $customer): array => [$customer->id => "{$customer->full_name} ({$customer->email})"])
                ->all());
        }

        $created = $configured->getFilter('created_at');
        if ($created instanceof Filter) {
            $created
                ->schema([
                    DatePicker::make('from')->label('Dibuat dari'),
                    DatePicker::make('to')->label('Dibuat sampai'),
                ])
                ->query(static fn (Builder $query, array $data): Builder => $query
                    ->when($data['from'] ?? null, static fn (Builder $carts, string $date): Builder => $carts->whereDate('created_at', '>=', $date))
                    ->when($data['to'] ?? null, static fn (Builder $carts, string $date): Builder => $carts->whereDate('created_at', '<=', $date)))
                ->indicateUsing(static fn (array $data): array => array_values(array_filter([
                    filled($data['from'] ?? null)
                        ? Indicator::make('Dibuat dari '.Carbon::parse($data['from'])->translatedFormat('j M Y'))->removeField('from')
                        : null,
                    filled($data['to'] ?? null)
                        ? Indicator::make('Dibuat sampai '.Carbon::parse($data['to'])->translatedFormat('j M Y'))->removeField('to')
                        : null,
                ])));
        }

        return $configured;
    }
}
