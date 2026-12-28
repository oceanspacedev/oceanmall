<?php

declare(strict_types=1);

namespace App\Livewire\Shopper;

use App\Support\ProviderNames;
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
                    ->dateTime('d M Y')
                    ->description(static fn (PaymentTransaction $record): string => $record->created_at?->format('H:i') ?? ''),
                TextColumn::make('type')
                    ->label('Transaksi')
                    ->formatStateUsing(static fn (mixed $state): string => match (self::code($state)) {
                        'initiate' => 'Tagihan dibuat',
                        'authorize' => 'Dana ditahan',
                        'capture' => 'Dana diterima',
                        'refund' => 'Dana dikembalikan',
                        'cancel' => 'Tagihan dibatalkan',
                        default => ucfirst(self::code($state)),
                    })
                    ->description(static fn (PaymentTransaction $record): ?string => filled($record->driver) ? ProviderNames::payment((string) $record->driver) : null),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (mixed $state): string => match (self::code($state)) {
                        'success' => 'Berhasil',
                        'pending' => 'Menunggu',
                        'failed' => 'Gagal',
                        default => ucfirst(self::code($state)),
                    })
                    ->color(static fn (mixed $state): string => match (self::code($state)) {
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
                    ->wrap()
                    ->extraAttributes(['class' => 'break-all'])
                    ->description(static fn (PaymentTransaction $record): ?string => filled($record->notes) ? (string) $record->notes : null)
                    ->copyable(),
            ])
            ->paginated(false)
            ->emptyStateHeading('Belum ada transaksi pembayaran')
            ->emptyStateDescription('Belum ada transaksi pembayaran tercatat untuk pesanan ini.');
    }

    private static function code(mixed $state): string
    {
        return $state instanceof BackedEnum ? (string) $state->value : (string) $state;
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
