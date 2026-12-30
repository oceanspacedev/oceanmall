<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Products;

use App\Livewire\Shopper\Forms\StockQuantity;
use App\Livewire\Shopper\SchemaFields;
use App\Stock\BundleContents;
use App\Stock\BundleItem;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Mckenziearts\Icons\Untitledui\Enums\Untitledui;
use Shopper\Core\Models\InventoryHistory;

class Inventory extends \Shopper\Livewire\Components\Products\Form\Inventory
{
    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);

        foreach (SchemaFields::named($schema, 'security_stock') as $field) {
            StockQuantity::limit($field);
        }

        return $schema;
    }

    /**
     * What the product consists of when it is a bundle: its stock follows
     * that, so the form has no stock to change.
     *
     * @return list<BundleItem>
     */
    #[Computed]
    public function bundleItems(): array
    {
        return BundleContents::now($this->product->getMorphClass(), [(int) $this->product->id])[(int) $this->product->id] ?? [];
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(fn (): ?string => $this->bundleItems === [] ? null : 'Stok mengikuti isi bundle')
            ->description(fn (): ?Htmlable => $this->bundleItems === [] ? null : BundleStockNote::render($this->product, $this->bundleItems))
            ->query(
                InventoryHistory::with(['stockable', ...StockHistory::RELATIONS])
                    ->where('stockable_id', $this->product->id)
                    ->whereIn('stockable_type', array_unique([$this->product->getMorphClass(), 'product']))
                    ->latest()
            )
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('shopper::words.date'))
                    ->since()
                    ->sortable(),
                TextColumn::make('event')
                    ->label(__('shopper::words.event'))
                    ->state(static fn (InventoryHistory $record): string => StockHistory::event($record))
                    ->description(static fn (InventoryHistory $record): ?string => ($staff = StockHistory::staff($record)) === null ? null : "Oleh {$staff}")
                    ->wrap(),
                TextColumn::make('inventory.name')
                    ->label(__('shopper::pages/settings/menu.location')),
                TextColumn::make('description')
                    ->label('Alasan / Catatan')
                    ->state(static fn (InventoryHistory $record): ?string => StockHistory::note($record))
                    ->wrap()
                    ->placeholder('-'),
                TextColumn::make('quantity')
                    ->label(__('shopper::pages/products.inventory.movement'))
                    ->formatStateUsing(static fn (InventoryHistory $record): string => StockHistory::movement($record))
                    ->color(static fn (InventoryHistory $record): string => str_starts_with(StockHistory::movement($record), '-') ? 'danger' : 'success')
                    ->alignRight()
                    ->summarize([
                        // A bundle's own rows move no stock: their sum is 0, whatever it can sell.
                        Sum::make()
                            ->label(__('shopper::words.total'))
                            ->visible(fn (): bool => $this->bundleItems === [])
                            ->numeric(),
                    ]),
            ])
            ->headerActions([
                Action::make('stock')
                    ->authorize('edit_products')
                    ->visible(fn (): bool => $this->bundleItems === [])
                    ->label(__('shopper::forms.label.add_stock'))
                    ->icon(Untitledui::Package)
                    ->color('gray')
                    ->modalWidth(Width::Large)
                    ->schema([
                        Select::make('inventory')
                            ->label(__('shopper::pages/products.inventory_name'))
                            ->relationship('inventory', 'name')
                            ->native(false)
                            ->required(),
                        StockQuantity::limit(TextInput::make('quantity')
                            ->label(__('shopper::forms.label.quantity'))
                            ->placeholder('Misalnya 50 atau -10')
                            ->required(), signed: true),
                        Textarea::make('reason')
                            ->label('Alasan Penyesuaian Stok')
                            ->placeholder('Contoh: Stock opname, barang masuk PO, barang rusak')
                            ->rows(2)
                            ->maxLength(255)
                            ->default('Penyesuaian stok manual'),
                    ])
                    ->action(function (array $data): void {
                        $inventoryId = (int) $data['inventory'];
                        $quantity = (int) $data['quantity'];
                        $reason = trim((string) ($data['reason'] ?? ''));

                        if ($quantity === 0) {
                            Notification::make()->title('Jumlah perubahan stok tidak boleh nol.')->warning()->send();

                            return;
                        }

                        if ($reason === '') {
                            Notification::make()->title('Alasan penyesuaian stok wajib diisi.')->danger()->send();

                            return;
                        }

                        $currentStock = $this->product->stockInventory($inventoryId);

                        if (! ($this->product->allow_backorder ?? false) && ($currentStock + $quantity) < 0) {
                            Notification::make()
                                ->title('Stok tidak boleh menjadi negatif.')
                                ->body("Stok saat ini di gudang ini hanya {$currentStock}.")
                                ->danger()
                                ->send();

                            return;
                        }

                        $actorId = Auth::id();

                        if ($quantity > 0) {
                            $this->product->mutateStock(
                                inventoryId: $inventoryId,
                                quantity: $quantity,
                                oldQuantity: $quantity,
                                event: __('shopper::pages/products.inventory.add'),
                                description: $reason,
                                userId: $actorId,
                            );
                        } else {
                            $this->product->decreaseStock(
                                inventoryId: $inventoryId,
                                quantity: abs($quantity),
                                oldQuantity: -1 * abs($quantity),
                                event: __('shopper::pages/products.inventory.remove'),
                                description: $reason,
                                userId: $actorId,
                            );
                        }

                        Notification::make()
                            ->title(__('shopper::notifications.update', ['item' => __('shopper::words.stock')]))
                            ->success()
                            ->send();

                        $this->dispatch('inventory.updated');
                    }),
            ]);
    }
}
