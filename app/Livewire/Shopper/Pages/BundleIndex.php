<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use App\Actions\Product\BundleCsv;
use App\Actions\Product\BundleImport;
use App\Actions\Product\ImportBundles;
use App\Actions\Product\SaveBundle;
use App\Livewire\Shopper\Bundles\BundleList;
use App\Livewire\Shopper\Bundles\BundleSkus;
use App\Livewire\Shopper\NoMatch;
use App\Models\BundleComponent;
use App\Models\ProductVariant;
use App\Stock\BundleItem;
use App\Stock\BundleRefused;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Mckenziearts\Icons\Untitledui\Enums\Untitledui;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Bundle SKUs and what each consists of. Staff who see products read it;
 * staff who edit products link, change and unlink bundles, here or from a
 * CSV. Every change goes through SaveBundle.
 */
#[Layout('shopper::components.layouts.app')]
final class BundleIndex extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    /** The stock forms of a bundle SKU link here with its SKU searched. */
    #[Url(as: 'cari')]
    public $tableSearch = '';

    /** The CSV checked last, kept on the server until staff import or drop it. */
    #[Locked]
    public ?string $importKey = null;

    public function mount(): void
    {
        abort_unless(self::canBrowse(), 403);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, ?string $sortColumn, ?string $sortDirection, int|string $page, int|string $recordsPerPage): LengthAwarePaginator => $this->records($search, $sortColumn, $sortDirection, (int) $page, (int) $recordsPerPage))
            ->columns([
                TextColumn::make('name')
                    ->label('Bundle')
                    ->formatStateUsing(static fn (array $record): string => $record['title'])
                    ->description(static fn (array $record): ?string => $record['trashed'] ? trim(($record['product'] ?? '').' · di sampah', ' ·') : $record['product'])
                    ->weight('medium')
                    ->wrap()
                    ->url(static fn (array $record): ?string => $record['url'])
                    ->extraCellAttributes(['style' => 'min-width: 12rem;'])
                    ->sortable(),
                TextColumn::make('sku')
                    ->label('SKU')
                    ->placeholder('-')
                    // Real SKUs run to 30 characters: on one line they push the prices off a laptop's screen.
                    ->wrap()
                    ->extraCellAttributes(['style' => 'min-width: 9rem;'])
                    ->sortable(),
                TextColumn::make('contents')
                    ->label('Isi')
                    ->formatStateUsing(static fn (string $state): string => str_replace(' × ', "\u{00A0}×\u{00A0}", $state))
                    ->wrap()
                    ->extraCellAttributes(['style' => 'min-width: 12rem;']),
                TextColumn::make('stock')
                    ->label('Stok')
                    ->numeric()
                    ->alignRight(),
                TextColumn::make('price')
                    ->label('Harga jual')
                    ->formatStateUsing(static fn (?int $state): string => shopper_money_format((int) $state))
                    ->placeholder('-')
                    ->alignRight(),
                TextColumn::make('contents_price')
                    ->label('Harga isinya')
                    ->tooltip('Jumlah harga isinya bila dibeli satu per satu')
                    ->formatStateUsing(static fn (?int $state): string => shopper_money_format((int) $state))
                    ->description(static fn (array $record): ?string => self::costsMore($record['price'], $record['contents_price']) ? 'Bundle lebih mahal' : null)
                    ->color(static fn (array $record): ?string => self::costsMore($record['price'], $record['contents_price']) ? 'danger' : null)
                    ->placeholder('-')
                    ->alignRight(),
            ])
            ->searchable()
            ->searchPlaceholder('Cari nama atau SKU')
            ->defaultSort('name')
            ->paginated([25, 50, 100])
            ->recordActions([ActionGroup::make([$this->editAction(), $this->unlinkAction()])])
            ->emptyStateIcon(Untitledui::Package)
            ->emptyStateHeading(NoMatch::heading('Belum ada bundle'))
            ->emptyStateDescription(NoMatch::description('Tambah bundle atau impor CSV. Stok bundle lalu mengikuti stok isinya.'));
    }

    public function createAction(): Action
    {
        return Action::make('create')
            ->label('Tambah bundle')
            ->icon(Untitledui::Plus)
            ->authorize(static fn (): bool => self::canEdit())
            ->modalHeading('Tambah bundle')
            ->modalDescription('Stok bundle mengikuti stok isinya. Pesanan bundle mengambil stok isinya.')
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalSubmitActionLabel('Simpan')
            ->schema(fn (): array => $this->bundleForm(null))
            ->action(function (array $data, Schema $schema): void {
                // The picker offers SKUs that are no bundle.
                $this->saveBundle($data['sku'] ?? null, $data, $schema, expected: []);
            });
    }

    public function importAction(): Action
    {
        return Action::make('import')
            ->label('Impor CSV')
            ->icon(Untitledui::Upload)
            ->color('gray')
            ->authorize(static fn (): bool => self::canEdit())
            ->modalHeading('Impor isi bundle')
            ->modalDescription('Kolom sku_bundle, sku_isi dan jumlah, satu baris per isi; kolom lain diabaikan. Baris dengan sku_bundle yang sama menjadi isi bundle itu dan menggantikan isinya sekarang. Pisahkan dengan koma atau titik koma, paling banyak 5.000 baris. Sebelum menyimpan, ringkasannya tampil dulu.')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel('Periksa')
            ->schema([
                FileUpload::make('file')
                    ->label('Berkas CSV')
                    ->storeFiles(false)
                    ->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel', 'text/x-csv'])
                    ->maxSize(2048)
                    ->required(),
            ])
            ->action(function (array $data): void {
                $file = is_array($data['file']) ? reset($data['file']) : $data['file'];
                abort_unless($file instanceof TemporaryUploadedFile, 422);

                $this->checkImport((string) $file->get());
            });
    }

    public function exportAction(): Action
    {
        return Action::make('export')
            ->label('Ekspor CSV')
            ->icon(Untitledui::Download)
            ->color('gray')
            ->authorize(static fn (): bool => self::canBrowse())
            ->action(static fn (): StreamedResponse => response()->streamDownload(
                static function (): void {
                    echo BundleCsv::write(self::exportRows());
                },
                'oceanmall-bundle-'.now()->format('Ymd').'.csv',
                ['Content-Type' => 'text/csv; charset=UTF-8'],
            ));
    }

    public function confirmImportAction(): Action
    {
        return Action::make('confirmImport')
            ->label('Impor')
            ->authorize(static fn (): bool => self::canEdit())
            ->visible(fn (): bool => $this->importPreview?->failed() === false && self::changes($this->importPreview))
            ->action(function (): void {
                $checked = $this->checkedImport();

                if ($checked === null) {
                    $this->forgetImport();
                    Notification::make()->title('Pemeriksaan berkas sudah kedaluwarsa. Unggah berkasnya lagi.')->warning()->send();

                    return;
                }

                $result = resolve(ImportBundles::class)->apply($checked['csv'], $checked['result']->fingerprint, Auth::id());

                if ($result->applied) {
                    $this->forgetImport();
                    $this->flushCachedTableRecords();
                    Notification::make()
                        ->title('Impor selesai.')
                        ->body(sprintf('%d bundle baru, %d diubah, %d tidak berubah.', $result->new, $result->changed, $result->unchanged))
                        ->success()
                        ->send();

                    return;
                }

                $this->keepImport($checked['csv'], $result);
                Notification::make()
                    ->title($result->failed() ? 'Tidak ada yang disimpan.' : 'Data berubah sejak diperiksa.')
                    ->body($result->failed() ? 'Perbaiki berkasnya, lalu impor lagi.' : 'Periksa ringkasan yang baru, lalu impor lagi.')
                    ->warning()
                    ->send();
            });
    }

    public function dropImportAction(): Action
    {
        return Action::make('dropImport')
            ->label(fn (): string => $this->importPreview?->failed() === false && self::changes($this->importPreview) ? 'Batal' : 'Tutup')
            ->color('gray')
            ->action(fn () => $this->forgetImport());
    }

    /** The checked CSV's result, for the page. */
    #[Computed]
    public function importPreview(): ?BundleImport
    {
        return $this->checkedImport()['result'] ?? null;
    }

    public function render(): View
    {
        return view('livewire.shopper.pages.bundle-index')->title('Bundle');
    }

    public static function canBrowse(): bool
    {
        return Gate::allows('browse_products');
    }

    public static function canEdit(): bool
    {
        return Gate::allows('edit_products');
    }

    public static function changes(?BundleImport $result): bool
    {
        return $result !== null && $result->new + $result->changed > 0;
    }

    private function editAction(): Action
    {
        return Action::make('edit')
            ->label('Ubah isi')
            ->icon(Untitledui::Edit03)
            ->color('gray')
            ->authorize(static fn (): bool => self::canEdit())
            ->modalHeading(static fn (array $record): string => 'Ubah isi '.$record['name'])
            ->modalDescription(static fn (array $record): ?string => $record['trashed'] ? self::trashedNote($record) : null)
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalSubmitActionLabel('Simpan')
            ->modalSubmitAction(static fn (array $record): ?bool => $record['trashed'] ? false : null)
            ->fillForm(static fn (array $record): array => [
                'sku' => $record['__key'],
                'components' => BundleComponent::query()
                    ->where('bundle_type', $record['type'])
                    ->where('bundle_id', $record['id'])
                    ->orderBy('id')
                    ->get()
                    ->map(static fn (BundleComponent $row): array => ['sku' => $row->component_type.':'.$row->component_id, 'quantity' => $row->quantity])
                    ->all(),
                'opened' => self::opened($record),
            ])
            ->schema(fn (array $record): array => $record['trashed'] ? [] : [...$this->bundleForm($record['__key']), Hidden::make('opened')])
            ->action(function (array $record, array $data, Schema $schema): void {
                $this->saveBundle($record['__key'], $data, $schema, self::expected($data) ?? throw ValidationException::withMessages([
                    $schema->getStatePath().'.components' => 'Muat ulang halaman, lalu ubah isinya lagi.',
                ]));
            });
    }

    private function unlinkAction(): Action
    {
        return Action::make('unlink')
            ->label('Lepas bundle')
            ->icon(Untitledui::LinkBroken)
            ->color('danger')
            ->authorize(static fn (): bool => self::canEdit())
            ->requiresConfirmation()
            ->modalHeading(static fn (array $record): string => 'Lepas bundle '.$record['name'].'?')
            ->modalDescription(static fn (array $record): string => sprintf('Isinya sekarang %s. SKU ini jadi SKU biasa lagi. Stoknya 0 sampai stoknya diisi di halaman produk.', $record['contents']))
            ->modalSubmitActionLabel('Lepas bundle')
            ->fillForm(static fn (array $record): array => ['opened' => self::opened($record)])
            ->schema([Hidden::make('opened')])
            ->action(function (array $record, array $data): void {
                $sku = BundleSkus::find($record['__key'], trashed: true);
                $expected = self::expected($data);

                if ($sku === null || $expected === null) {
                    Notification::make()->title($sku === null ? 'SKU ini sudah tidak ada.' : 'Muat ulang halaman, lalu lepas bundlenya lagi.')->danger()->send();

                    return;
                }

                try {
                    resolve(SaveBundle::class)->handle($sku, [], Auth::id(), $expected);
                } catch (BundleRefused $refused) {
                    Notification::make()->title('Bundle tidak dilepas.')->body($refused->getMessage())->danger()->send();

                    return;
                }

                $this->flushCachedTableRecords();
                Notification::make()->title(BundleSkus::name($sku).' sekarang SKU biasa.')->success()->send();
            });
    }

    /**
     * @return array<int, mixed>
     */
    private function bundleForm(?string $bundleKey): array
    {
        $chosen = static fn (Get $get): ?string => $bundleKey ?? (is_string($get('sku')) ? $get('sku') : null);

        return [
            Select::make('sku')
                ->label('SKU bundle')
                ->helperText($bundleKey === null ? 'Varian, atau produk tanpa varian. Cari dengan nama atau SKU.' : null)
                ->searchable()
                ->getSearchResultsUsing(static fn (string $search): array => BundleSkus::search($search, exceptBundles: true))
                ->getOptionLabelUsing(static fn (mixed $value): ?string => BundleSkus::labelOf($value))
                ->required($bundleKey === null)
                ->live()
                ->disabled($bundleKey !== null)
                ->dehydrated($bundleKey === null),
            Callout::make('Stok SKU ini')
                ->description(static fn (Get $get): ?string => self::stockNote($chosen($get)))
                ->visible(static fn (Get $get): bool => self::stockNote($chosen($get)) !== null)
                ->status(static fn (Get $get): string => str_starts_with((string) self::stockNote($chosen($get)), 'Stok sendiri') ? 'warning' : 'info'),
            Repeater::make('components')
                ->label('Isi bundle')
                ->helperText(sprintf('1 sampai %d SKU, masing-masing dengan jumlahnya dalam satu bundle.', SaveBundle::MAX_COMPONENTS))
                ->schema([
                    Select::make('sku')
                        ->label('SKU isi')
                        ->searchable()
                        ->getSearchResultsUsing(static fn (string $search): array => BundleSkus::search($search))
                        ->getOptionLabelUsing(static fn (mixed $value): ?string => BundleSkus::labelOf($value))
                        ->required()
                        ->distinct()
                        ->live(),
                    TextInput::make('quantity')
                        ->label('Jumlah')
                        ->integer()
                        ->minValue(1)
                        ->maxValue(SaveBundle::MAX_QUANTITY)
                        ->default(1)
                        ->required()
                        ->live(onBlur: true),
                ])
                ->table([
                    TableColumn::make('SKU isi')->markAsRequired(),
                    TableColumn::make('Jumlah')->markAsRequired()->width('8rem'),
                ])
                ->minItems(1)
                ->maxItems(SaveBundle::MAX_COMPONENTS)
                ->defaultItems(1)
                ->reorderable(false)
                ->addActionLabel('Tambah isi')
                ->live(),
            Callout::make('Bundle lebih mahal dari isinya')
                ->description(static fn (Get $get): ?string => self::priceNote($chosen($get), (array) $get('components')))
                ->visible(static fn (Get $get): bool => self::priceNote($chosen($get), (array) $get('components')) !== null)
                ->warning(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, int>  $expected  What the SKU held when the form opened (SaveBundle::held())
     */
    private function saveBundle(mixed $bundleKey, array $data, Schema $schema, array $expected): void
    {
        abort_unless(self::canEdit(), 403);

        $sku = BundleSkus::find($bundleKey);

        if ($sku === null) {
            throw ValidationException::withMessages([$schema->getStatePath().'.sku' => 'SKU ini tidak ditemukan. Pilih SKU lain.']);
        }

        $components = [];

        foreach (array_values((array) ($data['components'] ?? [])) as $row) {
            $component = BundleSkus::parse($row['sku'] ?? null);

            if ($component === null) {
                throw ValidationException::withMessages([$schema->getStatePath().'.components' => 'Pilih SKU untuk setiap isi.']);
            }

            $components[] = [...$component, 'quantity' => (int) ($row['quantity'] ?? 0)];
        }

        try {
            resolve(SaveBundle::class)->handle($sku, $components, Auth::id(), $expected);
        } catch (BundleRefused $refused) {
            throw ValidationException::withMessages([$schema->getStatePath().'.components' => $refused->getMessage()]);
        }

        $this->flushCachedTableRecords();
        Notification::make()->title('Isi bundle '.BundleSkus::name($sku).' disimpan.')->success()->send();
    }

    /**
     * Said instead of the form for a bundle in the trash (SaveBundle refuses it too).
     *
     * @param  array{name: string, product: ?string}  $record
     */
    private static function trashedNote(array $record): string
    {
        return sprintf('Produk %s ada di sampah. Pulihkan produknya dulu, lalu ubah isi paketnya.', $record['product'] ?? $record['name']);
    }

    /**
     * What the bundle of a row holds as its form opens, kept in the form: a
     * save checks it against what it holds then (SaveBundle).
     *
     * @param  array{type: string, id: int}  $record
     */
    private static function opened(array $record): string
    {
        return (string) json_encode((object) SaveBundle::held($record['type'], (int) $record['id']));
    }

    /**
     * The form's opened contents read back; null when the form has none
     * that reads (a page from before it kept them).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, int>|null
     */
    private static function expected(array $data): ?array
    {
        $opened = json_decode(is_string($data['opened'] ?? null) ? $data['opened'] : '', true);

        if (! is_array($opened)) {
            return null;
        }

        foreach ($opened as $key => $units) {
            if (BundleSkus::parse($key) === null || ! is_int($units)) {
                return null;
            }
        }

        return $opened;
    }

    /** What happens to the SKU's own stock once it is a bundle; nothing to say for a bundle already. */
    private static function stockNote(?string $key): ?string
    {
        $sku = BundleSkus::find($key);

        if ($sku === null || BundleComponent::query()->where('bundle_type', $sku->getMorphClass())->where('bundle_id', $sku->getKey())->exists()) {
            return null;
        }

        $own = BundleSkus::ownStock($sku);

        return $own === 0
            ? 'Stok bundle mengikuti isinya.'
            : sprintf('Stok sendiri %s unit akan dikosongkan. Stok bundle lalu mengikuti isinya.', number_format($own, 0, ',', '.'));
    }

    /**
     * Said when the bundle costs more than its contents bought one by one; it
     * is still saved.
     *
     * @param  array<mixed>  $rows  The form's components
     */
    private static function priceNote(?string $key, array $rows): ?string
    {
        $bundle = BundleSkus::parse($key);
        $components = [];

        foreach ($rows as $row) {
            $component = BundleSkus::parse(is_array($row) ? ($row['sku'] ?? null) : null);
            $quantity = is_array($row) && is_numeric($row['quantity'] ?? null) ? (int) $row['quantity'] : 0;

            if ($component === null || $quantity < 1) {
                return null;
            }

            $components[] = [...$component, 'quantity' => $quantity];
        }

        if ($bundle === null || $components === []) {
            return null;
        }

        $prices = BundleSkus::prices([$bundle, ...$components]);
        $price = $prices[$key] ?? null;
        $contents = BundleList::contentsPrice($components, $prices);

        return self::costsMore($price, $contents)
            ? sprintf('Harga jual %s, isinya dibeli satu per satu %s. Bundle tetap bisa disimpan.', shopper_money_format((int) $price), shopper_money_format((int) $contents))
            : null;
    }

    private static function costsMore(?int $price, ?int $contents): bool
    {
        return $price !== null && $contents !== null && $price > $contents;
    }

    private function records(?string $search, ?string $sortColumn, ?string $sortDirection, int $page, int $recordsPerPage): LengthAwarePaginator
    {
        $bundles = collect(BundleList::all())->filter(static fn (array $bundle): bool => BundleList::matches($bundle, $search));

        if ($sortColumn === 'sku') {
            $bundles = $bundles->sortBy(static fn (array $bundle): string => mb_strtolower((string) $bundle['sku']), SORT_NATURAL);
        }

        if ($sortDirection === 'desc') {
            $bundles = $bundles->reverse();
        }

        $shown = $bundles->forPage($page, $recordsPerPage)->all();
        $figures = BundleList::figures($shown);

        return new LengthAwarePaginator(
            collect($shown)->map(static fn (array $bundle, string $key): array => [
                '__key' => $key,
                'type' => $bundle['type'],
                'id' => $bundle['id'],
                'name' => $bundle['name'],
                ...self::nameLines($bundle['sku_model'], $bundle['name']),
                'sku' => $bundle['sku'],
                'contents' => BundleList::contents($bundle['items']),
                'url' => $bundle['trashed'] ? null : self::skuUrl($bundle['sku_model']),
                'trashed' => $bundle['trashed'],
                ...$figures[$key],
            ])->all(),
            $bundles->count(),
            $recordsPerPage,
            $page,
        );
    }

    /**
     * A variant's own name over its product's, so the column stays narrow.
     *
     * @return array{title: string, product: ?string}
     */
    private static function nameLines(mixed $sku, string $name): array
    {
        return $sku instanceof ProductVariant && filled($sku->name) && filled($sku->product?->name)
            ? ['title' => (string) $sku->name, 'product' => (string) $sku->product->name]
            : ['title' => $name, 'product' => null];
    }

    private static function skuUrl(mixed $sku): string
    {
        return $sku instanceof ProductVariant
            ? route('shopper.products.variant', ['product' => $sku->product_id, 'variant' => $sku->id])
            : route('shopper.products.edit', ['product' => $sku->id, 'tab' => 'inventory']);
    }

    /** @return iterable<list<string|int|null>> */
    private static function exportRows(): iterable
    {
        // A SKU in the trash is left out: an import could not read it back.
        foreach (array_filter(BundleList::all(), static fn (array $bundle): bool => ! $bundle['trashed']) as $bundle) {
            foreach ($bundle['items'] as $item) {
                /** @var BundleItem $item */
                yield [$bundle['sku'], $bundle['name'], $item->sku, $item->name, $item->quantity];
            }
        }
    }

    private function checkImport(string $csv): void
    {
        $this->importKey = (string) Str::uuid();
        $this->keepImport($csv, resolve(ImportBundles::class)->check($csv));
    }

    private function keepImport(string $csv, BundleImport $result): void
    {
        Cache::put($this->importCacheKey(), [
            'user' => Auth::id(),
            'csv' => $csv,
            'result' => [
                'errors' => $result->errors,
                'new' => $result->new,
                'changed' => $result->changed,
                'unchanged' => $result->unchanged,
                'cleared' => $result->cleared,
                'fingerprint' => $result->fingerprint,
                'changes' => $result->changes,
            ],
        ], now()->addHour());

        unset($this->importPreview);
    }

    /** @return array{csv: string, result: BundleImport}|null */
    private function checkedImport(): ?array
    {
        if ($this->importKey === null) {
            return null;
        }

        $checked = Cache::get($this->importCacheKey());

        if (! is_array($checked) || ($checked['user'] ?? null) !== Auth::id()) {
            return null;
        }

        return ['csv' => (string) $checked['csv'], 'result' => new BundleImport(...$checked['result'])];
    }

    private function forgetImport(): void
    {
        Cache::forget($this->importCacheKey());
        $this->importKey = null;
        unset($this->importPreview);
    }

    private function importCacheKey(): string
    {
        return 'cpanel.bundle-import.'.$this->importKey;
    }
}
