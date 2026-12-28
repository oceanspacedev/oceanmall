<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use App\Actions\Cpanel\VerifyPaymentProof;
use App\Actions\Orders\ClaimBankTransfer;
use App\Livewire\Shopper\Forms\MoneyInput;
use App\Livewire\Shopper\NoMatch;
use App\Models\OrderPaymentProof;
use App\Models\User;
use App\Payment\PaymentActions;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Throwable;

#[Layout('shopper::components.layouts.app')]
final class ManualPaymentProofs extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    public string $statusFilter = 'pending';

    public function updatedStatusFilter(): void
    {
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                OrderPaymentProof::query()
                    ->with(['order', 'uploader'])
                    ->when($this->statusFilter !== 'all', fn ($q) => $q->where('status', $this->statusFilter))
                    ->latest('id')
            )
            ->columns([
                TextColumn::make('order.number')
                    ->label('No. Pesanan')
                    ->formatStateUsing(static fn (?string $state): string => $state ? '#'.$state : '-')
                    ->weight('semibold')
                    ->searchable()
                    ->url(static fn (OrderPaymentProof $record): ?string => $record->order
                        ? route('shopper.orders.detail', $record->order)
                        : null),
                TextColumn::make('sender_name')
                    ->label('Pengirim & Bank')
                    ->state(static fn (OrderPaymentProof $record): string => trim(($record->sender_bank ?: 'Bank').' · '.($record->sender_name ?: ($record->uploader?->full_name ?? '-'))))
                    ->description(static fn (OrderPaymentProof $record): string => (string) ($record->uploader?->email ?? ''))
                    ->searchable(['sender_name', 'sender_bank']),
                TextColumn::make('transfer_amount')
                    ->label('Nominal Transfer')
                    ->formatStateUsing(static fn (mixed $state, OrderPaymentProof $record): string => $state
                        ? shopper_money_format((int) $state, (string) ($record->order?->currency_code ?? 'IDR'))
                        : '-')
                    ->alignRight(),
                TextColumn::make('original_name')
                    ->label('Berkas Bukti')
                    ->limit(20)
                    ->tooltip(static fn (OrderPaymentProof $record): ?string => $record->original_name)
                    ->color('primary')
                    ->url(static fn (OrderPaymentProof $record): ?string => $record->order
                        ? route('shopper.orders.payment-proofs.show', ['order' => $record->order->id, 'proof' => $record->id])
                        : null, shouldOpenInNewTab: true),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (OrderPaymentProof $record): string => $record->statusLabel())
                    ->color(static fn (string $state): string => match ($state) {
                        OrderPaymentProof::STATUS_PENDING => 'warning',
                        OrderPaymentProof::STATUS_APPROVED => 'success',
                        OrderPaymentProof::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    })
                    ->description(static fn (OrderPaymentProof $record): ?string => $record->status === OrderPaymentProof::STATUS_PENDING && ! self::awaitsPayment($record)
                        ? 'Pesanan sudah tidak menunggu pembayaran. Tutup dengan Tolak.'
                        : null)
                    ->wrap(),
                TextColumn::make('created_at')
                    ->label('Diunggah')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
            ])
            ->recordActions([
                Action::make('viewFile')
                    ->label('Lihat Bukti')
                    ->icon('heroicon-o-eye')
                    ->iconButton()
                    ->tooltip('Lihat Bukti')
                    ->color('gray')
                    ->visible(static fn (OrderPaymentProof $record): bool => $record->order !== null)
                    ->url(static fn (OrderPaymentProof $record): string => route('shopper.orders.payment-proofs.show', [
                        'order' => $record->order->id,
                        'proof' => $record->id,
                    ]), shouldOpenInNewTab: true),
                Action::make('approveProof')
                    ->label('Setujui')
                    ->icon('heroicon-o-check-circle')
                    ->color('primary')
                    ->visible(fn (OrderPaymentProof $record): bool => $record->status === OrderPaymentProof::STATUS_PENDING
                        && self::awaitsPayment($record)
                        && ($this->actor()->isAdmin() || Gate::allows('orders-mark-paid')))
                    ->modalHeading('Setujui Bukti Transfer & Tandai Lunas')
                    ->modalDescription(static fn (OrderPaymentProof $record): string => 'Konfirmasi dana masuk untuk pesanan #'.($record->order?->number ?? '-').'.')
                    ->schema([
                        MoneyInput::make('verified_amount')
                            ->currency(static fn (OrderPaymentProof $record): string => (string) ($record->order->currency_code ?? shopper_currency()))
                            ->label('Nominal Diverifikasi')
                            ->required()
                            ->default(static fn (OrderPaymentProof $record): int => (int) ($record->transfer_amount ?: ($record->order?->price_amount ?? 0))),
                        TextInput::make('bank_reference')
                            ->label('Referensi Mutasi Bank')
                            ->required()
                            ->maxLength(ClaimBankTransfer::MAX_REFERENCE_LENGTH),
                    ])
                    ->action(function (OrderPaymentProof $record, array $data): void {
                        $actor = $this->actor();
                        abort_unless($actor->isAdmin() || Gate::allows('orders-mark-paid'), 403);

                        try {
                            resolve(VerifyPaymentProof::class)->approve(
                                proof: $record,
                                actor: $actor,
                                verifiedAmount: isset($data['verified_amount']) ? (int) $data['verified_amount'] : null,
                                bankReference: (string) $data['bank_reference'],
                            );
                            Notification::make()->title('Bukti transfer disetujui, pesanan lunas.')->success()->send();
                        } catch (Throwable $e) {
                            Notification::make()->title('Bukti transfer belum disetujui.')->body($e->getMessage())->danger()->send();
                        }
                    }),
                Action::make('rejectProof')
                    ->label('Tolak')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (OrderPaymentProof $record): bool => $record->status === OrderPaymentProof::STATUS_PENDING
                        && ($this->actor()->isAdmin() || Gate::allows('orders-mark-paid')))
                    ->modalHeading('Tolak Bukti Transfer')
                    ->schema([
                        // The buyer reads it as written: no sentence of ours to type after.
                        Textarea::make('reason')
                            ->label('Alasan Penolakan')
                            ->helperText('Pembeli membaca alasan ini.')
                            ->rows(2)
                            ->required()
                            ->maxLength(500)
                            ->placeholder('Contoh: Mutasi belum masuk ke rekening toko.'),
                    ])
                    ->action(function (OrderPaymentProof $record, array $data): void {
                        $actor = $this->actor();
                        abort_unless($actor->isAdmin() || Gate::allows('orders-mark-paid'), 403);

                        resolve(VerifyPaymentProof::class)->reject(
                            $record,
                            $actor,
                            trim((string) $data['reason']),
                        );
                        Notification::make()->title('Bukti transfer ditolak.')->success()->send();
                    }),
            ])
            ->emptyStateHeading(NoMatch::heading('Belum ada bukti transfer manual'))
            ->emptyStateDescription(NoMatch::description('Bukti transfer yang diunggah pelanggan pada metode transfer manual akan muncul di sini.'));
    }

    public function render(): View
    {
        $actor = $this->actor();
        abort_unless($actor->isAdmin() || Gate::allows('browse_orders'), 403);

        $counts = OrderPaymentProof::query()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $tabs = [
            [
                'key' => 'pending',
                'label' => 'Menunggu',
                'badge' => (int) ($counts[OrderPaymentProof::STATUS_PENDING] ?? 0),
                'badgeColor' => 'warning',
            ],
            [
                'key' => 'approved',
                'label' => 'Disetujui',
                'badge' => (int) ($counts[OrderPaymentProof::STATUS_APPROVED] ?? 0),
                'badgeColor' => 'success',
            ],
            [
                'key' => 'rejected',
                'label' => 'Ditolak',
                'badge' => (int) ($counts[OrderPaymentProof::STATUS_REJECTED] ?? 0),
                'badgeColor' => 'danger',
            ],
            [
                'key' => 'all',
                'label' => 'Semua',
                'badge' => (int) $counts->sum(),
                'badgeColor' => 'gray',
            ],
        ];

        return view('shopper.livewire.pages.manual-payment-proofs', [
            'tabs' => $tabs,
        ])->title('Verifikasi Transfer Bank Manual');
    }

    /** A proof of an order paid or cancelled meanwhile can only be closed: approving it is refused. */
    private static function awaitsPayment(OrderPaymentProof $proof): bool
    {
        return $proof->order !== null && resolve(PaymentActions::class)->awaitingPayment($proof->order);
    }

    private function actor(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
