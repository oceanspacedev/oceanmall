<?php

declare(strict_types=1);

namespace App\Livewire\Shopper;

use BackedEnum;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Enums\FontFamily;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Shopper\Core\Models\Order;
use Shopper\Payment\Models\PaymentTransaction;

final class OrderPaymentTransactions extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    #[Locked]
    public Order $order;

    #[On('order.updated')]
    public function refreshOrder(): void
    {
        $this->order->refresh();
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                PaymentTransaction::query()
                    ->where('order_id', $this->order->id)
                    ->latest('id')
            )
            ->columns([
                TextColumn::make('created_at')
                    ->label('Waktu')
                    ->dateTime('d M Y H:i'),
                TextColumn::make('driver')
                    ->label('Driver')
                    ->fontFamily(FontFamily::Mono),
                TextColumn::make('type')
                    ->label('Tipe')
                    ->formatStateUsing(static fn (mixed $state): string => strtoupper(
                        $state instanceof BackedEnum ? (string) $state->value : (string) $state
                    )),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (mixed $state): string => $state instanceof BackedEnum
                        ? (string) $state->value
                        : (string) $state)
                    ->color(static fn (mixed $state): string => match (
                        $state instanceof BackedEnum ? (string) $state->value : (string) $state
                    ) {
                        'success' => 'success',
                        'pending' => 'warning',
                        'failed' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('amount')
                    ->label('Nominal')
                    ->formatStateUsing(static fn (mixed $state, PaymentTransaction $record): string => shopper_money_format(
                        (int) $state,
                        (string) $record->currency_code
                    ))
                    ->alignEnd()
                    ->weight('medium'),
                TextColumn::make('reference')
                    ->label('Referensi')
                    ->placeholder('-')
                    ->fontFamily(FontFamily::Mono)
                    ->copyable(),
                TextColumn::make('notes')
                    ->label('Catatan')
                    ->placeholder('-')
                    ->wrap(),
            ])
            ->paginated(false)
            ->emptyStateHeading('Belum ada transaksi pembayaran')
            ->emptyStateDescription('Belum ada transaksi pembayaran tercatat untuk pesanan ini.');
    }

    public function render(): View
    {
        $user = auth()->user();
        abort_unless($user !== null && ($user->isAdmin() || Gate::allows('read_orders') || Gate::allows('browse_orders')), 403);

        return view('shopper.livewire.order-payment-transactions', [
            'transactionsCount' => $this->order->paymentTransactions()->count(),
        ]);
    }
}
