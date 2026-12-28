<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Livewire;

use App\Integrations\Csa\Actions\CancelOrderInCsa;
use App\Integrations\Csa\Actions\ReconcileCsaRecord;
use App\Integrations\Csa\Actions\SyncOrderToCsa;
use App\Integrations\Csa\Actions\SyncReturnToCsa;
use App\Integrations\Csa\Csa;
use App\Integrations\Csa\Models\CsaSyncRecord;
use App\Integrations\Csa\Support\CsaSettings;
use App\Livewire\Shopper\NoMatch;
use App\Models\OrderReturnRequest;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema as DbSchema;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Shopper\Components\Section;
use Shopper\Components\Separator;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Throwable;

/**
 * @property-read Schema $form
 */
#[Layout('shopper::components.layouts.app')]
final class CsaIntegrationPage extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    public string $activeTab = 'queue'; // queue | config

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function mount(CsaSettings $settings): void
    {
        $user = auth()->user();
        abort_unless(
            $user !== null && ($user->isAdmin() || Gate::allows('finance-dashboard') || $user->can('browse_orders')),
            403,
        );

        $this->fillFormFromSettings($settings);
    }

    public function updatedActiveTab(string $tab): void
    {
        if (! in_array($tab, ['queue', 'config'], true)) {
            $this->activeTab = 'queue';
        }
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                CsaSyncRecord::query()
                    ->with('order')
                    ->latest('id')
            )
            ->columns([
                TextColumn::make('pos_reference')
                    ->label('No. Pesanan')
                    ->formatStateUsing(static fn (?string $state): string => $state ? '#'.$state : '-')
                    ->weight('semibold')
                    ->searchable()
                    ->sortable()
                    ->url(static fn (CsaSyncRecord $record): ?string => $record->order instanceof Order
                        ? route('shopper.orders.detail', ['order' => $record->order])
                        : null),
                TextColumn::make('api_type')
                    ->label('API')
                    ->badge()
                    ->formatStateUsing(static fn (string $state, CsaSyncRecord $record): string => $record->isReturn()
                        ? "{$state} · Retur"
                        : $state)
                    ->color(static fn (CsaSyncRecord $record): string => $record->isReturn() ? 'warning' : 'gray'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(static fn (string $state): string => match ($state) {
                        CsaSyncRecord::STATUS_SYNCED => 'Tersinkron',
                        CsaSyncRecord::STATUS_PENDING => 'Pending',
                        CsaSyncRecord::STATUS_PROCESSING => 'Memproses',
                        CsaSyncRecord::STATUS_CANCEL_PENDING => 'Proses Batal',
                        CsaSyncRecord::STATUS_CANCELLED => 'Dibatalkan',
                        CsaSyncRecord::STATUS_FAILED => 'Gagal Posting',
                        CsaSyncRecord::STATUS_CANCEL_FAILED => 'Gagal Batal',
                        default => strtoupper($state),
                    })
                    ->color(static fn (string $state): string => match ($state) {
                        CsaSyncRecord::STATUS_SYNCED => 'success',
                        CsaSyncRecord::STATUS_PENDING, CsaSyncRecord::STATUS_PROCESSING, CsaSyncRecord::STATUS_CANCEL_PENDING => 'info',
                        CsaSyncRecord::STATUS_CANCELLED => 'gray',
                        CsaSyncRecord::STATUS_FAILED, CsaSyncRecord::STATUS_CANCEL_FAILED => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('csa_document_number')
                    ->label('Dokumen CSA')
                    ->placeholder('-')
                    ->searchable()
                    ->copyable()
                    ->description(static fn (CsaSyncRecord $record): ?string => $record->csa_warehouse_id
                        ? 'Gudang: '.$record->csa_warehouse_id
                        : null),
                TextColumn::make('last_error')
                    ->label('Catatan / Error')
                    ->placeholder('-')
                    ->limit(48)
                    ->tooltip(static fn (CsaSyncRecord $record): ?string => $record->last_error)
                    ->color('danger'),
                TextColumn::make('last_attempted_at')
                    ->label('Percobaan Terakhir')
                    ->dateTime('d M Y H:i')
                    ->placeholder('-')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        CsaSyncRecord::STATUS_SYNCED => 'Tersinkron',
                        CsaSyncRecord::STATUS_FAILED => 'Gagal Posting',
                        CsaSyncRecord::STATUS_CANCEL_FAILED => 'Gagal Batal',
                        CsaSyncRecord::STATUS_PENDING => 'Pending',
                        CsaSyncRecord::STATUS_CANCELLED => 'Dibatalkan',
                    ]),
                SelectFilter::make('api_type')
                    ->label('Jenis API')
                    ->options([
                        CsaSyncRecord::API_BJUAL => 'bjual_x (Penjualan Langsung)',
                        CsaSyncRecord::API_BSO => 'bso_x (Sales Order)',
                    ]),
            ])
            ->recordActions([
                Action::make('retry')
                    ->label('Kirim Ulang')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->color('primary')
                    ->visible(fn (CsaSyncRecord $record): bool => $this->canManageSync() && $record->canPush() && Csa::configured())
                    ->action(function (CsaSyncRecord $record): void {
                        abort_unless($this->canManageSync(), 403);

                        try {
                            if ($record->isReturn()) {
                                $rmaId = (int) str_replace('rma-', '', (string) $record->document_kind);
                                $rma = OrderReturnRequest::query()->findOrFail($rmaId);
                                $updated = resolve(SyncReturnToCsa::class)->handle($rma, forceWhenDisabled: true);
                            } else {
                                if (! $record->order instanceof Order) {
                                    return;
                                }
                                $updated = resolve(SyncOrderToCsa::class)->handle($record->order, forceWhenDisabled: true);
                            }

                            Notification::make()
                                ->title("Pesanan #{$record->pos_reference} tersinkron ke CSA ({$updated->csa_document_number}).")
                                ->success()
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()
                                ->title("Gagal sinkron #{$record->pos_reference}")
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                Action::make('reconcileManual')
                    ->label('Rekonsiliasi')
                    ->icon('heroicon-o-link')
                    ->color('gray')
                    ->modalHeading('Rekonsiliasi Manual Dokumen CSA')
                    ->modalDescription(static fn (CsaSyncRecord $record): string => "Gunakan bila transaksi #{$record->pos_reference} sebenarnya sudah tercatat di CSA (misalnya setelah jaringan terputus, lalu kiriman ulangnya ditolak karena dobel). Masukkan ccusid & nomor dokumen dari CSA agar status tersinkron dan dapat dibatalkan di kemudian hari.")
                    ->schema([
                        TextInput::make('csa_customer_id')
                            ->label('Kode Customer CSA (ccusid)')
                            ->required()
                            ->maxLength(80),
                        TextInput::make('csa_document_number')
                            ->label('Nomor Dokumen CSA (cconum / csonum)')
                            ->required()
                            ->maxLength(100),
                        TextInput::make('csa_site_id')
                            ->label('Site CSA (csiteid, opsional)')
                            ->placeholder('PUSAT')
                            ->maxLength(60),
                        TextInput::make('csa_warehouse_id')
                            ->label('Gudang CSA (cwhseid, opsional)')
                            ->maxLength(80),
                    ])
                    ->visible(fn (CsaSyncRecord $record): bool => $this->canManageSync() && $record->canReconcile())
                    ->action(function (CsaSyncRecord $record, array $data): void {
                        abort_unless($this->canManageSync(), 403);

                        try {
                            $reconciled = resolve(ReconcileCsaRecord::class)->handle(
                                record: $record,
                                csaCustomerId: (string) ($data['csa_customer_id'] ?? ''),
                                csaDocumentNumber: (string) ($data['csa_document_number'] ?? ''),
                                csaSiteId: isset($data['csa_site_id']) ? (string) $data['csa_site_id'] : null,
                                csaWarehouseId: isset($data['csa_warehouse_id']) ? (string) $data['csa_warehouse_id'] : null,
                            );

                            Notification::make()
                                ->title("Record #{$reconciled->pos_reference} direkonsiliasi ke dokumen {$reconciled->csa_document_number}.")
                                ->success()
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()
                                ->title("Gagal rekonsiliasi #{$record->pos_reference}")
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                Action::make('cancelCsa')
                    ->label('Batalkan')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Batalkan Dokumen di CSA')
                    ->modalDescription(static fn (CsaSyncRecord $record): string => "Kirim action:cancel ke CSA untuk dokumen {$record->csa_document_number} (#{$record->pos_reference})?")
                    ->visible(fn (CsaSyncRecord $record): bool => $this->canManageSync() && $record->canCancel() && Csa::configured())
                    ->action(function (CsaSyncRecord $record): void {
                        abort_unless($this->canManageSync(), 403);

                        if (! $record->order instanceof Order) {
                            return;
                        }

                        try {
                            resolve(CancelOrderInCsa::class)->handle($record->order, $record);
                            Notification::make()
                                ->title("Dokumen CSA #{$record->pos_reference} dibatalkan.")
                                ->success()
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()
                                ->title("Gagal batal CSA #{$record->pos_reference}")
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                Action::make('inspectJson')
                    ->label('Payload')
                    ->icon('heroicon-o-code-bracket')
                    ->color('gray')
                    ->modalHeading(static fn (CsaSyncRecord $record): string => "Payload CSA — #{$record->pos_reference} ({$record->api_type})")
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->modalContent(static function (CsaSyncRecord $record): HtmlString {
                        $req = e(json_encode($record->request_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');
                        $res = e(json_encode($record->response_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');
                        $status = $record->last_http_status !== null ? "HTTP {$record->last_http_status}" : '-';

                        return new HtmlString(<<<HTML
                            <div class="space-y-4 text-xs">
                                <div>
                                    <p class="mb-1.5 font-semibold text-gray-700 dark:text-gray-300">Request Payload</p>
                                    <pre class="max-h-64 overflow-auto rounded-lg bg-gray-100 p-3 font-mono text-gray-800 dark:bg-gray-900 dark:text-gray-200">{$req}</pre>
                                </div>
                                <div>
                                    <p class="mb-1.5 font-semibold text-gray-700 dark:text-gray-300">Response Payload ({$status})</p>
                                    <pre class="max-h-64 overflow-auto rounded-lg bg-gray-100 p-3 font-mono text-gray-800 dark:bg-gray-900 dark:text-gray-200">{$res}</pre>
                                </div>
                            </div>
                        HTML);
                    }),
            ])
            ->emptyStateHeading(NoMatch::heading('Belum ada riwayat sinkronisasi CSA'))
            ->emptyStateDescription(NoMatch::description('Transaksi yang dikirim ke CSA (bjual_x / bso_x) akan muncul secara otomatis di sini beserta nomor dokumen dan statusnya.'));
    }

    public function form(Schema $schema): Schema
    {
        $paymentMethods = PaymentMethod::query()
            ->where('is_enabled', true)
            ->orderBy('id')
            ->get(['id', 'slug', 'title']);

        $inventories = Inventory::query()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get(['id', 'code', 'name']);

        $bankFields = [
            TextInput::make('default_bank_code')
                ->label('Kode Bank Default (Fallback)')
                ->placeholder('mis. KTOKO atau BBCA1')
                ->helperText('Dipakai jika metode bayar di bawah belum diisi kode bank CSA-nya.')
                ->maxLength(50)
                ->columnSpanFull(),
        ];

        foreach ($paymentMethods as $method) {
            $slug = strtolower(trim((string) $method->slug));
            $bankFields[] = TextInput::make("bank_map.{$slug}")
                ->label((string) $method->title)
                ->placeholder('Fallback ke default')
                ->helperText($slug)
                ->maxLength(50);
        }

        $warehouseFields = [
            TextInput::make('default_warehouse_id')
                ->label('Kode Gudang Default (Fallback)')
                ->placeholder('Kosong = ikut default gudang customer CSA')
                ->maxLength(50)
                ->columnSpanFull(),
        ];

        foreach ($inventories as $inv) {
            $code = strtolower(trim((string) $inv->code));
            $warehouseFields[] = TextInput::make("warehouse_map.{$code}")
                ->label((string) $inv->name)
                ->placeholder('Fallback ke default')
                ->helperText($code)
                ->maxLength(50);
        }

        return $schema
            ->components([
                Section::make('Status Koneksi (.env)')
                    ->aside()
                    ->compact()
                    ->description('Kredensial koneksi CSA Core dibaca langsung dari .env (CSA_BASE_URL & CSA_SECRET_KEY) demi keamanan.')
                    ->extraAttributes(['class' => 'sh-section-aside'])
                    ->columns(2)
                    ->schema([
                        TextInput::make('_env_base_url')
                            ->label('CSA_BASE_URL')
                            ->disabled()
                            ->dehydrated(false)
                            ->placeholder('(belum diisi di .env)'),
                        TextInput::make('_env_secret_key')
                            ->label('CSA_SECRET_KEY (header: secretkey)')
                            ->disabled()
                            ->dehydrated(false)
                            ->placeholder('(belum diisi di .env)'),
                    ]),

                Separator::make(),

                Section::make('Alur Posting & Parameter Utama')
                    ->aside()
                    ->compact()
                    ->description('Atur jenis dokumen CSA (bjual_x / bso_x), trigger otomatis, konteks customer, PPN, satuan, dan ongkir.')
                    ->extraAttributes(['class' => 'sh-section-aside'])
                    ->columns(2)
                    ->schema([
                        Toggle::make('enabled')
                            ->label('Aktifkan Sinkronisasi CSA')
                            ->helperText('Matikan sementara tanpa menghapus kredensial .env.')
                            ->columnSpanFull(),
                        Toggle::make('auto_cancel')
                            ->label('Batalkan di CSA saat pesanan dibatalkan')
                            ->helperText('Otomatis kirim action:cancel dengan (ccusid, pos_reference, cconum/csonum) bila order batal.')
                            ->columnSpanFull(),
                        Toggle::make('include_shipping')
                            ->label('Masukkan Ongkir ke Field nadj')
                            ->helperText('Ongkir dicatat di nadj (tidak kena PPN) agar total paymentInfo sama persis dengan nominal bayar customer.')
                            ->columnSpanFull(),
                        Toggle::make('require_reason_code')
                            ->label('Wajibkan Kode Reason (creason) saat nadj / nadj2 ≠ 0')
                            ->helperText('Direkomendasikan aktif: mencegah request gagal di CSA ketika Master Kode Reason Penjualan belum diisi.')
                            ->columnSpanFull(),
                        Select::make('api_type')
                            ->label('Jenis API CSA')
                            ->options([
                                CsaSyncRecord::API_BJUAL => 'bjual_x — Penjualan Langsung',
                                CsaSyncRecord::API_BSO => 'bso_x — Sales Order (+ Uang Muka)',
                            ])
                            ->native(false)
                            ->required(),
                        Select::make('trigger')
                            ->label('Kirim otomatis saat')
                            ->options([
                                'on_created' => 'Saat Order Dibuat (khusus bso_x / COD)',
                                'on_paid' => 'Saat Order Lunas (OrderPaid)',
                                'on_completed' => 'Saat Order Selesai (OrderCompleted)',
                                'manual' => 'Manual (cPanel / CLI saja)',
                            ])
                            ->native(false)
                            ->required(),
                        Select::make('customer_mode')
                            ->label('Mode Customer (ccusid)')
                            ->options([
                                'context' => 'Kosong (ikut konteks SecretKey CSA)',
                                'fixed' => 'Kode Customer Tetap',
                                'email' => 'Email Customer OceanMall',
                                'phone' => 'No. HP Customer OceanMall',
                            ])
                            ->native(false)
                            ->required(),
                        TextInput::make('default_customer_id')
                            ->label('Kode Customer Default (ccusid)')
                            ->placeholder('Kosongkan untuk konteks SecretKey')
                            ->maxLength(80),
                        TextInput::make('doc_number_prefix')
                            ->label('Prefix Nomor Dokumen (cconum / csonum)')
                            ->placeholder('Kosong atau mis. OM?')
                            ->maxLength(30),
                        TextInput::make('ppn_percent')
                            ->label('Persen PPN (npctppn)')
                            ->placeholder('Kosong = ikut Parameter Khusus CSA')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(100),
                        TextInput::make('default_uom')
                            ->label('Satuan Default (cuom)')
                            ->placeholder('PCS / GR (bso_x boleh kosong = ikut Master Item)')
                            ->helperText('Wajib untuk bjual_x; pada bso_x boleh dikosongkan agar mengikuti satuan Master Item CSA.')
                            ->maxLength(20),
                        TextInput::make('shipping_reason_code')
                            ->label('Kode Reason Ongkir (creason)')
                            ->placeholder('Sesuai Master Kode Reason Penjualan CSA')
                            ->maxLength(50),
                        TextInput::make('shipping_description')
                            ->label('Deskripsi Ongkir (cadjdesc)')
                            ->required()
                            ->maxLength(100),
                        TextInput::make('other_fee_reason_code')
                            ->label('Kode Reason Biaya Lain 2 (creason2)')
                            ->placeholder('Opsional')
                            ->maxLength(50),
                        TextInput::make('other_fee_description')
                            ->label('Deskripsi Biaya Lain 2 (cadjdesc2)')
                            ->required()
                            ->maxLength(100),
                    ]),

                Separator::make(),

                Section::make('Mapping Kode Bank CSA (cbnkid)')
                    ->aside()
                    ->compact()
                    ->description('Petakan setiap metode pembayaran OceanMall ke Kode Bank di Master Bank CSA (mis. BBCA1, BBRI1, BQRIS, KTOKO).')
                    ->extraAttributes(['class' => 'sh-section-aside'])
                    ->columns(2)
                    ->schema($bankFields),

                Separator::make(),

                Section::make('Mapping Kode Gudang CSA (cwhseid)')
                    ->aside()
                    ->compact()
                    ->description('Opsional: kosongkan agar CSA memakai default gudang customer. Isi jika setiap gudang dipetakan spesifik.')
                    ->extraAttributes(['class' => 'sh-section-aside'])
                    ->columns(2)
                    ->schema($warehouseFields),
            ])
            ->statePath('data');
    }

    public function saveSettings(CsaSettings $settings): void
    {
        abort_unless($this->canManageSettings(), 403);

        $state = $this->form->getState();

        $settings->save([
            'enabled' => (bool) ($state['enabled'] ?? true),
            'api_type' => (string) ($state['api_type'] ?? CsaSyncRecord::API_BJUAL),
            'trigger' => (string) ($state['trigger'] ?? 'on_paid'),
            'auto_cancel' => (bool) ($state['auto_cancel'] ?? true),
            'customer_mode' => (string) ($state['customer_mode'] ?? 'context'),
            'default_customer_id' => (string) ($state['default_customer_id'] ?? ''),
            'default_warehouse_id' => (string) ($state['default_warehouse_id'] ?? ''),
            'default_bank_code' => (string) ($state['default_bank_code'] ?? ''),
            'doc_number_prefix' => (string) ($state['doc_number_prefix'] ?? ''),
            'default_uom' => (string) ($state['default_uom'] ?? ''),
            'ppn_percent' => ($state['ppn_percent'] === null || $state['ppn_percent'] === '')
                ? null
                : (float) $state['ppn_percent'],
            'include_shipping' => (bool) ($state['include_shipping'] ?? true),
            'require_reason_code' => (bool) ($state['require_reason_code'] ?? true),
            'shipping_reason_code' => (string) ($state['shipping_reason_code'] ?? ''),
            'shipping_description' => (string) ($state['shipping_description'] ?? 'Ongkos Kirim'),
            'other_fee_reason_code' => (string) ($state['other_fee_reason_code'] ?? ''),
            'other_fee_description' => (string) ($state['other_fee_description'] ?? 'Biaya Lainnya'),
            'bank_map' => is_array($state['bank_map'] ?? null) ? $state['bank_map'] : [],
            'warehouse_map' => is_array($state['warehouse_map'] ?? null) ? $state['warehouse_map'] : [],
        ]);

        Notification::make()
            ->title('Konfigurasi & mapping CSA berhasil disimpan.')
            ->success()
            ->send();
    }

    public function syncPendingNow(): void
    {
        abort_unless($this->canManageSync(), 403);

        if (! Csa::enabled()) {
            Notification::make()
                ->title('Integrasi CSA belum aktif')
                ->body('Pastikan CSA_BASE_URL & CSA_SECRET_KEY terisi di .env dan integrasi dalam kondisi aktif.')
                ->warning()
                ->send();

            return;
        }

        try {
            Artisan::call('csa:sync-pending', ['--limit' => 25]);
            $output = trim(Artisan::output());

            Notification::make()
                ->title($output !== '' ? $output : 'Antrean sinkronisasi CSA berhasil dijalankan.')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Notification::make()
                ->title('Gagal menjalankan sinkronisasi CSA')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function render(): View
    {
        $counts = [
            'synced' => 0,
            'failed' => 0,
            'pending' => 0,
            'cancelled' => 0,
        ];

        if (DbSchema::hasTable('csa_sync_records')) {
            $raw = CsaSyncRecord::query()
                ->selectRaw('status, count(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status')
                ->all();

            $counts['synced'] = (int) ($raw[CsaSyncRecord::STATUS_SYNCED] ?? 0);
            $counts['failed'] = (int) ($raw[CsaSyncRecord::STATUS_FAILED] ?? 0)
                + (int) ($raw[CsaSyncRecord::STATUS_CANCEL_FAILED] ?? 0);
            $counts['pending'] = (int) ($raw[CsaSyncRecord::STATUS_PENDING] ?? 0)
                + (int) ($raw[CsaSyncRecord::STATUS_PROCESSING] ?? 0)
                + (int) ($raw[CsaSyncRecord::STATUS_CANCEL_PENDING] ?? 0);
            $counts['cancelled'] = (int) ($raw[CsaSyncRecord::STATUS_CANCELLED] ?? 0);
        }

        $tabs = [
            [
                'key' => 'queue',
                'label' => 'Antrean & Riwayat Sinkronisasi',
                'badge' => $counts['failed'] > 0 ? $counts['failed'] : null,
                'badgeColor' => 'danger',
            ],
            [
                'key' => 'config',
                'label' => 'Konfigurasi & Mapping Parameter',
            ],
        ];

        $settings = resolve(CsaSettings::class);
        $warnings = [];
        $unmappedBanks = PaymentMethod::query()
            ->where('is_enabled', true)
            ->orderBy('id')
            ->get()
            ->filter(static fn (PaymentMethod $m): bool => $settings->resolveBankCode($m) === '')
            ->pluck('title')
            ->all();
        if ($unmappedBanks !== []) {
            $warnings[] = 'Metode bayar aktif tanpa Kode Bank CSA (cbnkid): '.implode(', ', array_slice($unmappedBanks, 0, 5))
                .(count($unmappedBanks) > 5 ? ' (+'.(count($unmappedBanks) - 5).' lainnya)' : '').'.';
        }
        if ($settings->includeShipping() && $settings->requireReasonCode() && $settings->shippingReasonCode() === '') {
            $warnings[] = 'Ongkir dimasukkan ke nadj tetapi Kode Reason Ongkir (creason) masih kosong. Lengkapi di tab Konfigurasi sebelum sinkron live.';
        }
        if ($settings->apiType() === CsaSyncRecord::API_BJUAL && $settings->defaultUom() === '') {
            $warnings[] = 'Mode bjual_x mewajibkan Satuan Default (cuom) terisi (mis. PCS atau GR).';
        }

        return view('csa::livewire.integration-page', [
            'configured' => Csa::configured(),
            'activeEnabled' => Csa::enabled(),
            'canManageSync' => $this->canManageSync(),
            'canManageSettings' => $this->canManageSettings(),
            'counts' => $counts,
            'tabs' => $tabs,
            'warnings' => $warnings,
        ])->title('Integrasi CSA');
    }

    private function canManageSync(): bool
    {
        $user = auth()->user();

        return $user !== null && (
            $user->isAdmin()
            || Gate::allows('finance-dashboard')
            || Gate::allows('manage-order-fulfillment')
        );
    }

    /**
     * Posting settings decide what reaches the books (PPN, customer, bank and
     * warehouse codes): a store setting, not something a report viewer changes.
     */
    private function canManageSettings(): bool
    {
        $user = auth()->user();

        return $user !== null && ($user->isAdmin() || Gate::allows('access_setting'));
    }

    private function fillFormFromSettings(CsaSettings $settings): void
    {
        $all = $settings->all();

        $this->form->fill([
            '_env_base_url' => Csa::baseUrl(),
            '_env_secret_key' => Csa::secretKey() !== '' ? '•••••••• (terkonfigurasi di .env)' : '',
            'enabled' => (bool) ($all['enabled'] ?? true),
            'api_type' => (string) ($all['api_type'] ?? CsaSyncRecord::API_BJUAL),
            'trigger' => (string) ($all['trigger'] ?? 'on_paid'),
            'auto_cancel' => (bool) ($all['auto_cancel'] ?? true),
            'customer_mode' => (string) ($all['customer_mode'] ?? 'context'),
            'default_customer_id' => (string) ($all['default_customer_id'] ?? ''),
            'default_warehouse_id' => (string) ($all['default_warehouse_id'] ?? ''),
            'default_bank_code' => (string) ($all['default_bank_code'] ?? ''),
            'doc_number_prefix' => (string) ($all['doc_number_prefix'] ?? ''),
            'default_uom' => (string) ($all['default_uom'] ?? 'PCS'),
            'ppn_percent' => $all['ppn_percent'] !== null ? (string) $all['ppn_percent'] : null,
            'include_shipping' => (bool) ($all['include_shipping'] ?? true),
            'require_reason_code' => (bool) ($all['require_reason_code'] ?? true),
            'shipping_reason_code' => (string) ($all['shipping_reason_code'] ?? ''),
            'shipping_description' => (string) ($all['shipping_description'] ?? 'Ongkos Kirim'),
            'other_fee_reason_code' => (string) ($all['other_fee_reason_code'] ?? ''),
            'other_fee_description' => (string) ($all['other_fee_description'] ?? 'Biaya Lainnya'),
            'bank_map' => is_array($all['bank_map'] ?? null) ? $all['bank_map'] : [],
            'warehouse_map' => is_array($all['warehouse_map'] ?? null) ? $all['warehouse_map'] : [],
        ]);
    }
}
