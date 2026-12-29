<?php

declare(strict_types=1);

namespace App\Livewire\Shopper;

use App\Actions\Shipping\EnsureOrderShipments;
use App\Actions\Warehouse\OverrideAllocation;
use App\Models\AllocationOverrideLog;
use App\Models\User;
use App\Support\OrderShipmentOpsPresenter;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Shopper\Core\Models\Order;
use Throwable;

/**
 * Multi-warehouse "move stock to another warehouse" card on the cpanel order
 * page. Provider-neutral: available for every order whose warehouse
 * shipments are not yet registered with a carrier or labelled, whatever the
 * shipping driver (part of the always-on oceanmall-store addon).
 */
final class OrderAllocationOverride extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    #[Locked]
    public Order $order;

    public ?int $shipment_line_id = null;

    public ?int $qty = null;

    public ?int $from_inventory_id = null;

    public ?int $to_inventory_id = null;

    public string $reason = '';

    /** @var list<string> the unanswered bookings (ShipmentMetadata::unansweredBooking()) staff did not find at the provider */
    public array $not_booked = [];

    public ?string $overrideError = null;

    public ?string $successMessage = null;

    public function mount(Order $order): void
    {
        Gate::authorize('print-shipment-label', $order);

        $this->order = $order;
        resolve(EnsureOrderShipments::class)->handle($this->order);
        $this->seedOverrideDefaults();
    }

    public function updatedShipmentLineId(): void
    {
        foreach (resolve(OrderShipmentOpsPresenter::class)->shipments($this->order) as $shipment) {
            foreach ($shipment['lines'] as $line) {
                if ((int) $line['id'] === (int) $this->shipment_line_id) {
                    $this->from_inventory_id = $shipment['inventory_id'];

                    return;
                }
            }
        }
    }

    public function overrideForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(['default' => 1, 'sm' => 2])
                    ->schema([
                        Select::make('shipment_line_id')
                            ->label('Pilih Produk')
                            ->options(fn (): array => collect($this->lineOptions())->pluck('label', 'id')->all())
                            ->native(false)
                            ->selectablePlaceholder(false)
                            ->required()
                            ->live()
                            ->columnSpanFull(),
                        TextInput::make('qty')
                            ->label('Jumlah (Qty)')
                            ->numeric()
                            ->minValue(1)
                            ->required(),
                        Select::make('from_inventory_id')
                            ->label('Gudang Asal')
                            ->options(fn (): array => collect($this->inventories())->pluck('name', 'id')->all())
                            ->native(false)
                            ->selectablePlaceholder(false)
                            ->required(),
                        Select::make('to_inventory_id')
                            ->label('Gudang Tujuan')
                            ->options(fn (): array => collect($this->inventories())->pluck('name', 'id')->all())
                            ->native(false)
                            ->selectablePlaceholder(false)
                            ->required()
                            ->columnSpanFull(),
                        Textarea::make('reason')
                            ->label('Alasan Override (Opsional)')
                            ->rows(2)
                            ->placeholder('Contoh: Stok gudang asal menipis / dekat alamat tujuan')
                            ->columnSpanFull(),
                        CheckboxList::make('not_booked')
                            ->label('Saya sudah cek dasbor penyedia pengiriman. Paket ini tidak terdaftar di sana:')
                            ->options($this->unansweredBookings(...))
                            ->visible(fn (): bool => $this->unansweredBookings() !== [])
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public function applyOverride(OverrideAllocation $overrideAllocation): void
    {
        Gate::authorize('override-allocation', $this->order);
        $this->overrideError = null;
        $this->successMessage = null;

        $this->validate([
            'shipment_line_id' => ['required', 'integer'],
            'qty' => ['required', 'integer', 'min:1'],
            'from_inventory_id' => ['required', 'integer'],
            'to_inventory_id' => ['required', 'integer', 'different:from_inventory_id'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $actor = auth()->user();
        if (! $actor instanceof User) {
            $this->overrideError = 'Authenticated admin user is required.';

            return;
        }

        try {
            $overrideAllocation->handle(
                $this->order,
                [[
                    'shipment_line_id' => $this->shipment_line_id,
                    'qty' => $this->qty,
                    'from_inventory_id' => $this->from_inventory_id,
                    'to_inventory_id' => $this->to_inventory_id,
                ]],
                $actor,
                trim($this->reason) !== '' ? trim($this->reason) : null,
                $this->not_booked,
            );
            $this->reason = '';
            $this->not_booked = [];
            $couriers = AllocationOverrideLog::query()
                ->where('order_id', $this->order->id)
                ->where('user_id', $actor->id)
                ->latest('id')
                ->first()
                ?->courierChanges() ?? [];
            $this->successMessage = 'Stok berhasil dipindahkan ke gudang tujuan.'
                .($couriers === [] ? '' : ' '.implode('. ', $couriers).': layanan itu tidak tersedia dari gudangnya.');
        } catch (ValidationException $e) {
            $this->overrideError = collect($e->errors())->flatten()->first() ?? 'Could not move stock.';

            return;
        } catch (Throwable $e) {
            report($e);
            $this->overrideError = $e->getMessage() ?: 'Could not move stock.';

            return;
        }

        $this->order->refresh();
        $this->seedOverrideDefaults();
        $this->dispatch('order.updated');
    }

    public function render(): View
    {
        // The order page asked only on its first load: an update replays this panel's snapshot.
        abort_unless(Auth::user()?->isAdmin() || Gate::allows('read_orders'), 403);

        $inventories = $this->inventories();
        $lineOptions = $this->lineOptions();

        return view('livewire.shopper.order-allocation-override', [
            'successMessage' => $this->successMessage,
            'overrideError' => $this->overrideError,
            'inventories' => $inventories,
            // A second warehouse is needed to move stock anywhere, and only
            // staff allowed to override allocations should see the form.
            'canOverride' => $lineOptions !== []
                && count($inventories) > 1
                && Gate::allows('override-allocation', $this->order),
            'overrideLogs' => AllocationOverrideLog::query()
                ->with(['actor', 'fromInventory', 'toInventory'])
                ->where('order_id', $this->order->id)
                ->latest('id')
                ->limit(5)
                ->get(),
            'lineOptions' => $lineOptions,
        ]);
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function inventories(): array
    {
        return resolve(OrderShipmentOpsPresenter::class)->inventories();
    }

    /** @return array<string, string> */
    private function unansweredBookings(): array
    {
        return collect(resolve(OrderShipmentOpsPresenter::class)->shipments($this->order))
            ->whereNotNull('unanswered_booking')
            ->mapWithKeys(static fn (array $shipment): array => [
                $shipment['unanswered_booking'] => sprintf(
                    '%s, %s, dicoba %s',
                    $shipment['inventory_name'] ?? 'Gudang',
                    $shipment['carrier_name_display'],
                    Carbon::parse(Str::after($shipment['unanswered_booking'], '@'))->translatedFormat('d M Y H:i'),
                ),
            ])
            ->all();
    }

    /**
     * @return list<array{id: int, label: string, inventory_id: int}>
     */
    private function lineOptions(): array
    {
        $shipments = resolve(OrderShipmentOpsPresenter::class)->shipments($this->order);
        $overridable = array_values(array_filter(
            $shipments,
            static fn (array $shipment): bool => (bool) $shipment['can_override'],
        ));

        return collect($overridable)->flatMap(
            static fn (array $shipment): array => collect($shipment['lines'])->map(
                static fn (array $line): array => [
                    'id' => $line['id'],
                    'label' => $line['name'].' ×'.$line['qty'].' · '.($shipment['inventory_name'] ?? 'Warehouse'),
                    'inventory_id' => $shipment['inventory_id'],
                ],
            )->all(),
        )->values()->all();
    }

    private function seedOverrideDefaults(): void
    {
        $presenter = resolve(OrderShipmentOpsPresenter::class);
        $overridable = collect($presenter->shipments($this->order))->firstWhere('can_override', true);
        $inventories = $presenter->inventories();

        if ($overridable === null) {
            $this->shipment_line_id = null;
            $this->from_inventory_id = null;
            $this->to_inventory_id = null;

            return;
        }

        $firstLine = $overridable['lines'][0] ?? null;
        $this->shipment_line_id = $firstLine['id'] ?? null;
        $this->from_inventory_id = $overridable['inventory_id'] ?? null;
        $this->to_inventory_id = collect($inventories)
            ->first(fn (array $inventory): bool => $inventory['id'] !== $this->from_inventory_id)['id'] ?? null;
        $this->qty = 1;
    }
}
