<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use App\Actions\Cpanel\ProcessReturnRequest;
use App\Livewire\Shopper\Forms\MoneyInput;
use App\Models\OrderReturnRequest;
use App\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;
use RuntimeException;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\OrderRefund;

#[Layout('shopper::components.layouts.app')]
final class OrderReturns extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    public string $statusFilter = 'requested';

    public function updatedStatusFilter(): void
    {
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                OrderReturnRequest::query()
                    ->with(['order', 'customer'])
                    ->when($this->statusFilter !== 'all', fn ($q) => $q->where('status', $this->statusFilter))
                    ->latest('id')
            )
            ->columns([
                TextColumn::make('id')
                    ->label('RMA')
                    ->formatStateUsing(static fn (int $state): string => '#RMA-'.$state)
                    ->weight('semibold')
                    ->sortable(),
                TextColumn::make('order.number')
                    ->label('No. Pesanan')
                    ->formatStateUsing(static fn (?string $state): string => $state ? '#'.$state : '-')
                    ->searchable()
                    ->url(static fn (OrderReturnRequest $record): ?string => $record->order
                        ? route('shopper.orders.detail', $record->order)
                        : null),
                TextColumn::make('customer.full_name')
                    ->label('Pelanggan')
                    ->placeholder('-')
                    ->description(static fn (OrderReturnRequest $record): string => (string) ($record->customer?->email ?? '')),
                TextColumn::make('reason')
                    ->label('Alasan Retur')
                    ->description(static fn (OrderReturnRequest $record): string => (string) ($record->description ?? ''))
                    ->wrap(),
                TextColumn::make('items')
                    ->label('Barang Diretur')
                    ->state(static fn (OrderReturnRequest $record): string => collect((array) $record->items)
                        ->map(static fn (array $item): string => ($item['name'] ?? 'Item').' × '.($item['qty'] ?? 1))
                        ->implode(', '))
                    ->wrap(),
                TextColumn::make('evidence')
                    ->label('Bukti')
                    ->visible(fn (): bool => $this->canOpenEvidence())
                    ->state(static fn (OrderReturnRequest $record): string => collect(array_keys((array) $record->evidence_paths))
                        ->map(static fn (int $index): string => sprintf(
                            '<a href="%s" target="_blank" rel="noopener" class="text-primary-600 underline dark:text-primary-400">Bukti retur %d</a>',
                            e(route('shopper.orders.returns.evidence', [
                                'order' => $record->order_id,
                                'returnRequest' => $record->id,
                                'index' => $index,
                            ])),
                            $index + 1,
                        ))
                        ->implode('<br>'))
                    ->html()
                    ->placeholder('-'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (string $state): string => match ($state) {
                        OrderReturnRequest::STATUS_REQUESTED => 'Baru',
                        OrderReturnRequest::STATUS_APPROVED => 'Disetujui',
                        OrderReturnRequest::STATUS_RESTOCKED => 'Sudah Restock',
                        OrderReturnRequest::STATUS_REFUNDED => 'Selesai Refund',
                        OrderReturnRequest::STATUS_REJECTED => 'Ditolak',
                        default => strtoupper($state),
                    })
                    ->color(static fn (string $state): string => match ($state) {
                        OrderReturnRequest::STATUS_REQUESTED => 'warning',
                        OrderReturnRequest::STATUS_APPROVED => 'info',
                        OrderReturnRequest::STATUS_RESTOCKED, OrderReturnRequest::STATUS_REFUNDED => 'success',
                        OrderReturnRequest::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('created_at')
                    ->label('Diajukan')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
            ])
            ->recordActions([
                Action::make('approveReturn')
                    ->label('Setujui')
                    ->icon('heroicon-o-check')
                    ->color('primary')
                    ->visible(fn (OrderReturnRequest $record): bool => $record->status === OrderReturnRequest::STATUS_REQUESTED
                        && ($this->actor()->isAdmin() || Gate::allows('orders-refund')))
                    ->modalHeading('Setujui Permintaan Retur (RMA)')
                    ->schema([
                        Textarea::make('notes')
                            ->label('Catatan / Instruksi Pengiriman Balik')
                            ->rows(2),
                    ])
                    ->action(function (OrderReturnRequest $record, array $data): void {
                        $actor = $this->actor();
                        abort_unless($actor->isAdmin() || Gate::allows('orders-refund'), 403);

                        try {
                            resolve(ProcessReturnRequest::class)->approve(
                                $record,
                                $actor,
                                filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                            );
                        } catch (RuntimeException $e) {
                            self::notifyRefused($e);

                            return;
                        }

                        Notification::make()->title('Retur disetujui.')->success()->send();
                    }),
                Action::make('restockReturn')
                    ->label('Terima & Restock')
                    ->icon('heroicon-o-archive-box-arrow-down')
                    ->color('success')
                    ->visible(fn (OrderReturnRequest $record): bool => $record->status === OrderReturnRequest::STATUS_APPROVED
                        && ! $record->restocked_at
                        && ($this->actor()->isAdmin() || Gate::allows('manage-order-fulfillment')))
                    ->modalHeading('Konfirmasi Barang Diterima & Kembalikan ke Stok')
                    ->schema(static fn (OrderReturnRequest $record): array => [
                        // Empty: back to the warehouses that shipped the units
                        // (ProcessReturnRequest::restock() asks for one when that is ambiguous).
                        Select::make('inventory_id')
                            ->label('Gudang Penerima')
                            ->options(static fn (): array => Inventory::query()->orderByDesc('is_default')->pluck('name', 'id')->all())
                            ->placeholder('Gudang asal pengiriman')
                            ->helperText('Kosongkan untuk mengembalikan stok ke gudang yang mengirim barangnya.'),
                        ...self::splitFields($record),
                    ])
                    ->action(function (OrderReturnRequest $record, array $data): void {
                        $actor = $this->actor();
                        abort_unless($actor->isAdmin() || Gate::allows('manage-order-fulfillment'), 403);

                        $inventoryId = filled($data['inventory_id'] ?? null) ? (int) $data['inventory_id'] : null;

                        try {
                            resolve(ProcessReturnRequest::class)->restock($record, $actor, $inventoryId, self::split($data));
                        } catch (RuntimeException $e) {
                            self::notifyRefused($e);

                            return;
                        }

                        Notification::make()->title('Stok retur dikembalikan.')->success()->send();
                    }),
                Action::make('refundReturn')
                    ->label('Catat Refund')
                    ->icon('heroicon-o-banknotes')
                    ->color('warning')
                    ->visible(fn (OrderReturnRequest $record): bool => $record->canMoveTo(OrderReturnRequest::STATUS_REFUNDED)
                        && ($this->actor()->isAdmin() || Gate::allows('orders-refund')))
                    ->modalHeading('Catat Pengembalian Dana Retur')
                    ->schema(static fn (OrderReturnRequest $record): array => self::refundFields($record))
                    ->action(function (OrderReturnRequest $record, array $data): void {
                        $actor = $this->actor();
                        abort_unless($actor->isAdmin() || Gate::allows('orders-refund'), 403);
                        $process = resolve(ProcessReturnRequest::class);

                        try {
                            if (filled($data['recorded_refund_id'] ?? null)) {
                                $process->settleWith($record, OrderRefund::query()->findOrFail((int) $data['recorded_refund_id']), $actor);
                            } else {
                                $process->refund($record, $actor, (int) ($data['amount'] ?? 0), reference: trim((string) ($data['reference'] ?? '')) ?: null);
                            }
                        } catch (RuntimeException $e) {
                            self::notifyRefused($e);

                            return;
                        }

                        Notification::make()->title('Refund retur dicatat.')->success()->send();
                    }),
                Action::make('rejectReturn')
                    ->label('Tolak')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->visible(fn (OrderReturnRequest $record): bool => $record->status === OrderReturnRequest::STATUS_REQUESTED
                        && ($this->actor()->isAdmin() || Gate::allows('orders-refund')))
                    ->modalHeading('Tolak Permintaan Retur')
                    ->schema([
                        // The buyer reads it as written: no sentence of ours to type after.
                        Textarea::make('notes')
                            ->label('Alasan Penolakan')
                            ->helperText('Pembeli membaca alasan ini.')
                            ->rows(2)
                            ->required()
                            ->maxLength(500)
                            ->placeholder('Contoh: Masa garansi produk sudah lewat.'),
                    ])
                    ->action(function (OrderReturnRequest $record, array $data): void {
                        $actor = $this->actor();
                        abort_unless($actor->isAdmin() || Gate::allows('orders-refund'), 403);

                        try {
                            resolve(ProcessReturnRequest::class)->reject(
                                $record,
                                $actor,
                                trim((string) $data['notes']),
                            );
                        } catch (RuntimeException $e) {
                            self::notifyRefused($e);

                            return;
                        }

                        Notification::make()->title('Retur ditolak.')->warning()->send();
                    }),
            ])
            ->emptyStateHeading('Belum ada pengajuan retur (RMA)')
            ->emptyStateDescription('Pengajuan retur barang dari pelanggan akan muncul di sini untuk ditinjau CS & gudang.');
    }

    public function render(): View
    {
        $actor = $this->actor();
        abort_unless($actor->isAdmin() || Gate::allows('browse_orders'), 403);

        $counts = OrderReturnRequest::query()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $tabs = [
            ['key' => 'requested', 'label' => 'Baru', 'badge' => (int) ($counts[OrderReturnRequest::STATUS_REQUESTED] ?? 0), 'badgeColor' => 'warning'],
            ['key' => 'approved', 'label' => 'Disetujui', 'badge' => (int) ($counts[OrderReturnRequest::STATUS_APPROVED] ?? 0), 'badgeColor' => 'info'],
            ['key' => 'restocked', 'label' => 'Sudah Restock', 'badge' => (int) ($counts[OrderReturnRequest::STATUS_RESTOCKED] ?? 0), 'badgeColor' => 'success'],
            ['key' => 'refunded', 'label' => 'Selesai Refund', 'badge' => (int) ($counts[OrderReturnRequest::STATUS_REFUNDED] ?? 0), 'badgeColor' => 'success'],
            ['key' => 'rejected', 'label' => 'Ditolak', 'badge' => (int) ($counts[OrderReturnRequest::STATUS_REJECTED] ?? 0), 'badgeColor' => 'danger'],
            ['key' => 'all', 'label' => 'Semua', 'badge' => (int) $counts->sum(), 'badgeColor' => 'gray'],
        ];

        return view('shopper.livewire.pages.order-returns', [
            'tabs' => $tabs,
        ])->title('Daftar Retur & RMA');
    }

    /** The rule of the evidence route and the order page (OrderFileController::showReturnEvidence). */
    private function canOpenEvidence(): bool
    {
        return $this->actor()->isAdmin() || Gate::allows('read_orders');
    }

    /**
     * One fieldset per returned product that came from several warehouses
     * (ProcessReturnRequest::splittable()): the units each warehouse takes
     * back, at most what it shipped and has not had back. Left empty, the
     * restock picks the warehouses itself when that is unambiguous; once
     * any field of a product is entered (0 too), its fields must add up to
     * the units returned, or the form shows the error and nothing is done.
     *
     * @return list<Fieldset>
     */
    private static function splitFields(OrderReturnRequest $record): array
    {
        $products = ProcessReturnRequest::splittable($record);
        $names = $products === [] ? collect() : Inventory::query()->pluck('name', 'id');

        return array_map(static fn (array $product): Fieldset => Fieldset::make(sprintf('%s × %d: unit per gudang', $product['name'], $product['qty']))
            ->schema(array_map(
                static fn (int $inventory, int $units): TextInput => TextInput::make(sprintf('split.item_%d.inventory_%d', $product['item_id'], $inventory))
                    ->label(sprintf('%s (maks. %d)', $names[$inventory] ?? '#'.$inventory, $units))
                    ->integer()
                    ->minValue(0)
                    ->maxValue($units)
                    ->rule(static fn (Get $get): Closure => self::splitAddsUp($get, $product, $inventory)),
                array_keys($product['warehouses']),
                $product['warehouses'],
            )), $products);
    }

    /**
     * A transfer to record now, or one staff already recorded on the order.
     *
     * @return list<Select|TextInput>
     */
    private static function refundFields(OrderReturnRequest $record): array
    {
        $recorded = ProcessReturnRequest::untiedRefunds($record)->latest('id')->get()
            ->mapWithKeys(static fn (OrderRefund $refund): array => [$refund->id => sprintf(
                '%s · %s',
                shopper_money_format((int) $refund->amount, (string) $refund->currency),
                $refund->reference,
            )])
            ->all();
        $isNew = static fn (Get $get): bool => blank($get('recorded_refund_id'));

        return [
            Select::make('recorded_refund_id')
                ->label('Refund yang sudah dicatat di pesanan')
                ->options($recorded)
                ->placeholder('Belum dicatat, isi di bawah')
                ->live()
                ->visible($recorded !== []),
            MoneyInput::make('amount')
                ->currency((string) ($record->order->currency_code ?? shopper_currency()))
                ->label('Nominal Refund')
                ->helperText('Terisi harga barang yang diretur, tanpa ongkir. Naikkan hanya bila toko juga mengganti ongkir.')
                ->minValue(1)
                ->required($isNew)
                ->visible($isNew)
                ->default(ProcessReturnRequest::paidForReturned($record)),
            TextInput::make('reference')
                ->label('Referensi Transfer')
                ->required($isNew)
                ->visible($isNew)
                ->maxLength(120),
        ];
    }

    /**
     * The rule ProcessReturnRequest::restock() applies to an entered split,
     * on the form: the product's entered fields add up to the units
     * returned. Reported once, on the first field entered.
     *
     * @param  array{item_id: int, qty: int}  $product
     */
    private static function splitAddsUp(Get $get, array $product, int $inventory): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($get, $product, $inventory): void {
            $entered = array_filter((array) $get('split.item_'.$product['item_id']), filled(...));
            $total = array_sum(array_map(intval(...), $entered));

            if (array_key_first($entered) === 'inventory_'.$inventory && $total !== $product['qty']) {
                $fail(__('Pembagian per gudang (:total unit) harus sama dengan jumlah barang retur (:qty unit).', ['total' => $total, 'qty' => $product['qty']]));
            }
        };
    }

    /**
     * The split the form holds, as ProcessReturnRequest::restock() takes it:
     * order item id => [inventory id => units].
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array<int, int>>
     */
    private static function split(array $data): array
    {
        $split = [];

        foreach ((array) ($data['split'] ?? []) as $item => $warehouses) {
            foreach ((array) $warehouses as $inventory => $units) {
                if (filled($units)) {
                    $split[(int) Str::after((string) $item, 'item_')][(int) Str::after((string) $inventory, 'inventory_')] = (int) $units;
                }
            }
        }

        return $split;
    }

    private static function notifyRefused(RuntimeException $e): void
    {
        Notification::make()->title('Gagal memproses retur.')->body($e->getMessage())->danger()->send();
    }

    private function actor(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
