<?php

declare(strict_types=1);

namespace App\Actions\Warehouse;

use App\Actions\Checkout\BuildShippingPackages;
use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\Shipping\NormalizeShipmentStatus;
use App\DTO\AllocationPlan;
use App\DTO\ShipmentDraft;
use App\Models\OrderShipment;
use App\Models\OrderShipmentLine;
use App\Models\User;
use App\Shipping\AddressDestination;
use App\Shipping\SelectedRate;
use App\Shipping\ShipmentFulfillment;
use App\Shipping\ShipmentMetadata;
use App\Shipping\ShippingCapabilities;
use App\Support\ShipmentItemValue;
use App\Support\StockLock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Models\PaymentTransaction;

final class OverrideAllocation
{
    /**
     * @param  list<array<string, mixed>>  $moves
     * @param  list<string>  $notBooked  the unanswered bookings (ShipmentMetadata::unansweredBooking()) staff did
     *                                   not find on the provider's dashboard: what stays in those parcels may be
     *                                   booked again
     */
    public function handle(Order $order, array $moves, ?User $actor = null, ?string $reason = null, array $notBooked = []): AllocationPlan
    {
        $parcels = OrderShipment::query()->where('order_id', $order->id)->orderBy('id')->pluck('id')->map(intval(...))->all();

        // A provider answering a booking has nowhere to record it once the
        // move emptied, and deleted, the parcel it was asked for.
        return ShipmentFulfillment::whileIdle($parcels, fn (): AllocationPlan => $this->move($order, $moves, $actor, $reason, $notBooked))
            ?? throw ValidationException::withMessages([
                'shipment' => __('Paket pesanan ini sedang didaftarkan ke layanan pengiriman. Coba lagi sebentar lagi.'),
            ]);
    }

    /**
     * @param  list<array<string, mixed>>  $moves
     * @param  list<string>  $notBooked
     */
    private function move(Order $order, array $moves, ?User $actor, ?string $reason, array $notBooked): AllocationPlan
    {
        return DB::transaction(function () use ($order, $moves, $actor, $reason, $notBooked): AllocationPlan {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->ensureOrderCanBeOverridden($order);
            $order->loadMissing('shippingAddress');
            $oldShippingTotal = $this->shipmentTotal($order);
            $normalizedMoves = $this->normalizeMoves($order, $moves);
            $sourceShipmentIds = $this->sourceShipmentIds($normalizedMoves);
            $affectedShipmentIds = $this->affectedShipmentIds($order, $normalizedMoves);

            $this->ensureShipmentsCanBeChanged($affectedShipmentIds, $sourceShipmentIds, $notBooked);
            // Every moved row at once, in the store's stock lock order, before
            // any stock is read: an order of the same goods waits at the
            // first one holding none (StockLock).
            StockLock::hold(array_map(fn (array $move): Model => $this->purchasable($move['purchasable_type'], $move['purchasable_id']), $normalizedMoves));
            $this->ensureDestinationStock($order, $normalizedMoves);

            $cleanReason = is_string($reason) && trim($reason) !== '' ? trim($reason) : null;

            foreach ($normalizedMoves as $move) {
                $this->transferStock($move, $order, $actor, $cleanReason);
                $targetShipment = $this->moveLine($order, $move);
                $affectedShipmentIds[] = (int) $targetShipment->id;
            }

            $this->deleteEmptyShipments($order);
            $couriers = $this->recalculateRates($order, array_values(array_unique($affectedShipmentIds)));
            $priceDelta = $this->updateOrderShippingTotal($order, $oldShippingTotal);
            $this->writeAuditLogs($order, $normalizedMoves, $actor, $cleanReason, $priceDelta, $couriers);

            return $this->allocationPlan($order);
        });
    }

    private function ensureOrderCanBeOverridden(Order $order): void
    {
        if (in_array($order->status, [OrderStatus::Cancelled, OrderStatus::Completed, OrderStatus::Archived], true)) {
            throw ValidationException::withMessages([
                'order' => __('Allocation cannot be changed for closed or cancelled orders.'),
            ]);
        }

        $metadata = $this->decodeMetadata($order->getAttribute('metadata'));
        if (filled($metadata['stock_released_at'] ?? null)) {
            throw ValidationException::withMessages([
                'order' => __('Allocation cannot be changed after order stock has been released.'),
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $moves
     * @return list<array{shipment_line_id: int, purchasable_type: string, purchasable_id: int, qty: int, from_inventory_id: int, to_inventory_id: int}>
     */
    private function normalizeMoves(Order $order, array $moves): array
    {
        if ($moves === []) {
            throw ValidationException::withMessages(['moves' => __('At least one allocation move is required.')]);
        }

        $normalized = [];

        foreach ($moves as $index => $move) {
            if (! is_array($move)) {
                throw ValidationException::withMessages(["moves.{$index}" => __('Allocation move must be an object.')]);
            }

            $quantity = (int) data_get($move, 'qty');
            $fromInventoryId = (int) data_get($move, 'from_inventory_id');
            $toInventoryId = (int) data_get($move, 'to_inventory_id');

            if ($quantity <= 0) {
                throw ValidationException::withMessages(["moves.{$index}.qty" => __('Quantity must be greater than zero.')]);
            }

            if ($fromInventoryId <= 0 || $toInventoryId <= 0 || $fromInventoryId === $toInventoryId) {
                throw ValidationException::withMessages(["moves.{$index}.to_inventory_id" => __('Choose a different destination inventory.')]);
            }

            $sourceLine = $this->sourceLine($order, $move, $fromInventoryId);

            if ($sourceLine->qty < $quantity) {
                throw ValidationException::withMessages(["moves.{$index}.qty" => __('Quantity exceeds the allocated shipment line quantity.')]);
            }

            $purchasableType = (string) (data_get($move, 'purchasable_type') ?: $sourceLine->purchasable_type);
            $purchasableId = (int) (data_get($move, 'purchasable_id') ?: $sourceLine->purchasable_id);

            if ($sourceLine->purchasable_type !== $purchasableType || (int) $sourceLine->purchasable_id !== $purchasableId) {
                throw ValidationException::withMessages(["moves.{$index}.shipment_line_id" => __('Shipment line does not match the requested purchasable.')]);
            }

            Inventory::query()->findOrFail($toInventoryId);

            $normalized[] = [
                'shipment_line_id' => (int) $sourceLine->id,
                'purchasable_type' => $purchasableType,
                'purchasable_id' => $purchasableId,
                'qty' => $quantity,
                'from_inventory_id' => $fromInventoryId,
                'to_inventory_id' => $toInventoryId,
            ];
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $move
     */
    private function sourceLine(Order $order, array $move, int $fromInventoryId): OrderShipmentLine
    {
        $activeShipmentIds = $this->activeShipments($order)
            ->filter(static fn (OrderShipment $shipment): bool => (int) $shipment->inventory_id === $fromInventoryId)
            ->pluck('id')
            ->all();

        $query = OrderShipmentLine::query()
            ->whereIn('order_shipment_id', $activeShipmentIds);

        $lineId = data_get($move, 'shipment_line_id');

        if ($lineId !== null) {
            return (clone $query)->whereKey((int) $lineId)->firstOrFail();
        }

        return $query
            ->where('purchasable_type', (string) data_get($move, 'purchasable_type'))
            ->where('purchasable_id', (int) data_get($move, 'purchasable_id'))
            ->firstOrFail();
    }

    /**
     * @param  list<array{shipment_line_id: int, from_inventory_id: int, to_inventory_id: int}>  $moves
     * @return list<int>
     */
    private function sourceShipmentIds(array $moves): array
    {
        $ids = [];

        foreach ($moves as $move) {
            $sourceLine = OrderShipmentLine::query()->with('shipment')->findOrFail($move['shipment_line_id']);

            if ($sourceLine->shipment) {
                $ids[] = (int) $sourceLine->shipment->id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<array{shipment_line_id: int, from_inventory_id: int, to_inventory_id: int}>  $moves
     * @return list<int>
     */
    private function affectedShipmentIds(Order $order, array $moves): array
    {
        $ids = [];
        $activeShipments = $this->activeShipments($order);

        foreach ($moves as $move) {
            $sourceLine = OrderShipmentLine::query()->with('shipment')->findOrFail($move['shipment_line_id']);

            if ($sourceLine->shipment) {
                $ids[] = (int) $sourceLine->shipment->id;
            }

            $targetShipmentId = $activeShipments
                ->first(static fn (OrderShipment $shipment): bool => (int) $shipment->inventory_id === $move['to_inventory_id'])
                ?->id;

            if ($targetShipmentId !== null) {
                $ids[] = (int) $targetShipmentId;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<int>  $shipmentIds
     * @param  list<int>  $sourceShipmentIds
     * @param  list<string>  $notBooked
     */
    private function ensureShipmentsCanBeChanged(array $shipmentIds, array $sourceShipmentIds, array $notBooked): void
    {
        $shipments = OrderShipment::query()
            ->whereIn('id', $shipmentIds)
            ->lockForUpdate()
            ->get();

        foreach ($shipments as $shipment) {
            if (
                in_array((int) $shipment->id, $sourceShipmentIds, true)
                && filled(data_get($shipment->metadata, ShipmentMetadata::RESHIP_OF_SHIPMENT_ID))
            ) {
                throw ValidationException::withMessages([
                    'shipment' => __('Allocation cannot be overridden for a reshipped parcel.'),
                ]);
            }

            if (! in_array($shipment->status, ['pending', 'ready'], true)) {
                throw ValidationException::withMessages([
                    'shipment' => __('Allocation can only be overridden before shipment labels are created.'),
                ]);
            }

            if ($this->filled($shipment->awb) || $this->filled($shipment->tracking_number)) {
                throw ValidationException::withMessages([
                    'shipment' => __('Allocation can only be overridden before AWB or tracking number is assigned.'),
                ]);
            }

            // Registered with a provider by any FulfillsShipments driver: the
            // provider order already points at this warehouse.
            if (ShipmentMetadata::externalReference($shipment) !== null) {
                throw ValidationException::withMessages([
                    'shipment' => __('Gudang tidak bisa dipindah setelah paket didaftarkan ke layanan pengiriman. Request pickup atau cetak resi dari gudang yang sudah terdaftar.'),
                ]);
            }

            $unanswered = ShipmentMetadata::unansweredBooking($shipment);

            if ($unanswered === null) {
                continue;
            }

            // Moved, it would be booked again next to a booking that may exist.
            if (! in_array($unanswered, $notBooked, true)) {
                throw ValidationException::withMessages([
                    'shipment' => __('Layanan pengiriman tidak memberi jawaban pasti saat paket ini didaftarkan, jadi paketnya mungkin sudah terdaftar. Cek dasbor penyedia dulu, lalu centang bahwa paketnya tidak ada di sana.'),
                ]);
            }

            $shipment->forceFill(['metadata' => Arr::except((array) $shipment->metadata, ShipmentMetadata::BOOKING_UNANSWERED_AT)])->save();
        }
    }

    private function filled(mixed $value): bool
    {
        return is_scalar($value) && trim((string) $value) !== '';
    }

    /**
     * @param  list<array{purchasable_type: string, purchasable_id: int, qty: int, from_inventory_id: int, to_inventory_id: int}>  $moves
     */
    private function ensureDestinationStock(Order $order, array $moves): void
    {
        $currentBeforeMoves = $this->currentAllocationTotals($order);
        $projected = $currentBeforeMoves;
        $destinationKeys = [];
        $runningStock = [];

        foreach ($moves as $move) {
            $fromKey = $this->stockKey($move['from_inventory_id'], $move['purchasable_type'], $move['purchasable_id']);
            $toKey = $this->stockKey($move['to_inventory_id'], $move['purchasable_type'], $move['purchasable_id']);

            if (! array_key_exists($fromKey, $runningStock)) {
                $runningStock[$fromKey] = (int) $this->purchasable($move['purchasable_type'], $move['purchasable_id'])
                    ->stockInventory($move['from_inventory_id']);
            }
            if (! array_key_exists($toKey, $runningStock)) {
                $runningStock[$toKey] = (int) $this->purchasable($move['purchasable_type'], $move['purchasable_id'])
                    ->stockInventory($move['to_inventory_id']);
            }

            // Simulate sequential execution (transferStock restores source then
            // debits destination): cyclic moves like C->B then B->A must not
            // drive B negative mid-loop.
            $runningStock[$fromKey] += $move['qty'];
            $runningStock[$toKey] -= $move['qty'];

            if ($runningStock[$toKey] < 0) {
                throw ValidationException::withMessages([
                    'stock' => __('Destination inventory does not have enough stock for this allocation.'),
                ]);
            }

            $projected[$fromKey] = ($projected[$fromKey] ?? 0) - $move['qty'];
            $projected[$toKey] = ($projected[$toKey] ?? 0) + $move['qty'];
            $destinationKeys[$toKey] = [
                'inventory_id' => $move['to_inventory_id'],
                'purchasable_type' => $move['purchasable_type'],
                'purchasable_id' => $move['purchasable_id'],
            ];
        }

        foreach ($destinationKeys as $key => $destination) {
            $purchasable = $this->purchasable($destination['purchasable_type'], $destination['purchasable_id']);
            $available = (int) $purchasable->stockInventory($destination['inventory_id']);
            $additionalNeeded = max(0, ($projected[$key] ?? 0) - ($currentBeforeMoves[$key] ?? 0));

            if ($available < $additionalNeeded) {
                throw ValidationException::withMessages([
                    'stock' => __('Destination inventory does not have enough stock for this allocation.'),
                ]);
            }
        }
    }

    /**
     * @return array<string, int>
     */
    private function currentAllocationTotals(Order $order): array
    {
        $totals = [];

        foreach ($this->activeShipments($order) as $shipment) {
            foreach ($shipment->lines as $line) {
                $key = $this->stockKey((int) $shipment->inventory_id, $line->purchasable_type, (int) $line->purchasable_id);
                $totals[$key] = ($totals[$key] ?? 0) + (int) $line->qty;
            }
        }

        return $totals;
    }

    private function stockKey(int $inventoryId, string $purchasableType, int $purchasableId): string
    {
        return "{$inventoryId}:{$purchasableType}:{$purchasableId}";
    }

    private function purchasable(string $purchasableType, int $purchasableId): Model
    {
        $class = Relation::getMorphedModel($purchasableType) ?? $purchasableType;
        $model = app($class)->newQuery()->find($purchasableId);

        if (! $model instanceof Model) {
            throw ValidationException::withMessages([
                'purchasable' => __('Unable to find the allocated product.'),
            ]);
        }

        return $model;
    }

    /**
     * @param  array{purchasable_type: string, purchasable_id: int, qty: int, from_inventory_id: int, to_inventory_id: int}  $move
     */
    private function transferStock(array $move, Order $order, ?User $actor = null, ?string $reason = null): void
    {
        $purchasable = $this->purchasable($move['purchasable_type'], $move['purchasable_id']);

        if (! method_exists($purchasable, 'mutateStock') || ! method_exists($purchasable, 'decreaseStock')) {
            return;
        }

        $suffix = $reason !== null ? " ({$reason})" : '';

        $purchasable->mutateStock(
            $move['from_inventory_id'],
            $move['qty'],
            abs($move['qty']),
            'allocation_override_restore',
            'Restore stock at source inventory after allocation override'.$suffix,
            $actor?->id,
            $order,
        );

        $purchasable->decreaseStock(
            $move['to_inventory_id'],
            $move['qty'],
            -1 * abs($move['qty']),
            'allocation_override_debit',
            'Debit stock at destination inventory after allocation override'.$suffix,
            $actor?->id,
            $order,
        );
    }

    /**
     * @param  array{shipment_line_id: int, purchasable_type: string, purchasable_id: int, qty: int, from_inventory_id: int, to_inventory_id: int}  $move
     */
    private function moveLine(Order $order, array $move): OrderShipment
    {
        $sourceLine = OrderShipmentLine::query()
            ->with('shipment')
            ->whereKey($move['shipment_line_id'])
            ->lockForUpdate()
            ->firstOrFail();

        if ($sourceLine->qty < $move['qty']) {
            throw ValidationException::withMessages(['qty' => __('Quantity exceeds the allocated shipment line quantity.')]);
        }

        if ($sourceLine->qty === $move['qty']) {
            $sourceLine->delete();
        } else {
            $sourceLine->update(['qty' => $sourceLine->qty - $move['qty']]);
        }

        $targetShipment = $this->activeShipments($order)
            ->first(static fn (OrderShipment $shipment): bool => (int) $shipment->inventory_id === $move['to_inventory_id']);

        if ($targetShipment instanceof OrderShipment) {
            $targetShipment = OrderShipment::query()->lockForUpdate()->findOrFail($targetShipment->id);
        } else {
            // The courier the buyer picked for these goods: re-quoting keeps it
            // when the new warehouse offers it (selectRate()).
            $source = $sourceLine->shipment;
            $targetShipment = OrderShipment::query()->create([
                'order_id' => $order->id,
                'inventory_id' => $move['to_inventory_id'],
                'currency_code' => $order->currency_code,
                'status' => NormalizeShipmentStatus::PENDING,
                'carrier_code' => $source?->carrier_code,
                'carrier_name' => $source?->carrier_name,
                'service_code' => $source?->service_code,
                'service_name' => $source?->service_name,
            ]);
        }

        $targetLine = $targetShipment->lines()
            ->where('purchasable_type', $move['purchasable_type'])
            ->where('purchasable_id', $move['purchasable_id'])
            ->first();

        if ($targetLine instanceof OrderShipmentLine) {
            $targetLine->update(['qty' => $targetLine->qty + $move['qty']]);
        } else {
            $targetShipment->lines()->create([
                'purchasable_type' => $move['purchasable_type'],
                'purchasable_id' => $move['purchasable_id'],
                'qty' => $move['qty'],
            ]);
        }

        return $targetShipment;
    }

    private function deleteEmptyShipments(Order $order): void
    {
        $deletableIds = $this->activeShipments($order)
            ->reject(static fn (OrderShipment $shipment): bool => filled(data_get($shipment->metadata, ShipmentMetadata::RESHIP_OF_SHIPMENT_ID)))
            ->pluck('id')
            ->all();

        if ($deletableIds === []) {
            return;
        }

        OrderShipment::query()
            ->where('order_id', $order->id)
            ->whereIn('id', $deletableIds)
            ->whereDoesntHave('lines')
            ->delete();
    }

    /**
     * @param  list<int>  $shipmentIds
     * @return list<string> each parcel whose courier the new quote replaced, as staff read it
     */
    private function recalculateRates(Order $order, array $shipmentIds): array
    {
        $replaced = [];
        $shipments = OrderShipment::query()
            ->with(['lines', 'inventory'])
            ->where('order_id', $order->id)
            ->whereIn('id', $shipmentIds)
            ->get();

        foreach ($shipments as $shipment) {
            if ($shipment->lines->isEmpty()) {
                continue;
            }

            $lines = $this->shipmentLines($shipment);
            $rates = resolve(FetchDeliveryRates::class)->handle(
                $this->shippingAddress($order),
                resolve(BuildShippingPackages::class)->handleFromLines($lines),
                (int) $shipment->inventory_id,
                ShipmentItemValue::forOrder($order, $lines),
                (string) $order->currency_code,
            );

            $rate = $this->selectRate($rates, $shipment);

            if ($rate === null) {
                throw ValidationException::withMessages([
                    'rates' => __('No delivery rates are available for the updated allocation.'),
                ]);
            }

            $existingMetadata = is_array($shipment->metadata) ? $shipment->metadata : [];
            $before = filled($shipment->carrier_code) && ! $this->matchesPreviousRate($rate, $shipment)
                ? $this->courierName($shipment->carrier_name ?: $shipment->carrier_code, $shipment->service_name ?: $shipment->service_code)
                : null;

            $shipment->update([
                'driver' => $this->rateString($rate, 'driver') ?? $shipment->driver,
                'carrier_id' => is_numeric($rate['carrier_id'] ?? null) ? (int) $rate['carrier_id'] : $shipment->carrier_id,
                'carrier_code' => $this->rateString($rate, 'carrier_code'),
                'carrier_name' => $this->rateString($rate, 'carrier_name') ?? $this->rateString($rate, 'name'),
                'service_code' => $this->rateString(['service_code' => SelectedRate::serviceCode($rate)], 'service_code') ?? $this->rateString($rate, 'id'),
                'service_name' => $this->rateString($rate, 'service_name') ?? $this->rateString($rate, 'description'),
                'cost' => $this->rateCost($rate),
                'currency_code' => $this->rateString($rate, 'currency_code') ?? $this->rateString($rate, 'currency') ?? $order->currency_code,
                'metadata' => array_merge($existingMetadata, ['rate' => $rate]),
            ]);

            $after = $this->courierName($shipment->carrier_name ?: $shipment->carrier_code, $shipment->service_name ?: $shipment->service_code);
            if ($before !== null && $before !== $after) {
                $replaced[] = sprintf('Paket %s dikirim dengan %s, bukan %s', $shipment->inventory?->name ?? 'gudang #'.$shipment->inventory_id, $after, $before);
            }
        }

        return $replaced;
    }

    private function courierName(?string $carrier, ?string $service): string
    {
        return trim(($carrier ?? '').' '.($service ?? ''));
    }

    /**
     * @return array<string, mixed>
     */
    private function shippingAddress(Order $order): array
    {
        $address = $order->shippingAddress;
        $metadata = $this->decodeMetadata($order->getAttribute('metadata'));
        $metadataAddress = data_get($metadata, 'shipping_address', []);

        if (! is_array($metadataAddress)) {
            $metadataAddress = [];
        }

        $shippingAddress = [
            'first_name' => $address?->first_name ?? '',
            'last_name' => $address?->last_name ?? '',
            'street_address' => $address?->street_address ?? '',
            'street_address_plus' => $address?->street_address_plus,
            'postal_code' => $address?->postal_code ?? '',
            'city' => $address?->city ?? '',
            'state' => $address?->state,
            'phone_number' => $address?->phone,
            'country_name' => $address?->country_name,
        ];

        $countryId = $metadataAddress['country_id']
            ?? $metadata['country_id']
            ?? $address?->getAttribute('country_id');

        if ($countryId !== null && (! is_scalar($countryId) || trim((string) $countryId) !== '')) {
            $shippingAddress['country_id'] = $countryId;
        }

        // Neutral destination fields (falls back to legacy rajaongkir_* keys).
        foreach (AddressDestination::fromInput([...$metadata, ...$metadataAddress]) as $key => $value) {
            $shippingAddress[$key] = $value;
        }

        return $shippingAddress;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeMetadata(mixed $metadata): array
    {
        if (is_array($metadata)) {
            return $metadata;
        }

        if (! is_string($metadata) || trim($metadata) === '') {
            return [];
        }

        $decoded = json_decode($metadata, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return list<array{purchasable_type: string, purchasable_id: int, qty: int}>
     */
    private function shipmentLines(OrderShipment $shipment): array
    {
        return $shipment->lines
            ->map(static fn (OrderShipmentLine $line): array => [
                'purchasable_type' => $line->purchasable_type,
                'purchasable_id' => (int) $line->purchasable_id,
                'qty' => (int) $line->qty,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rates
     * @return array<string, mixed>|null
     */
    private function selectRate(array $rates, OrderShipment $shipment): ?array
    {
        // Re-quoting never moves a parcel to another provider module: with
        // several configured, every provider's rows are quoted together, and
        // the customer paid this shipment's provider for it.
        // A manual / zone-option shipment is not any provider's: it may be
        // re-quoted by whatever the store offers, as before.
        $capabilities = resolve(ShippingCapabilities::class);
        $family = $capabilities->providerFamily(is_string($shipment->driver) ? $shipment->driver : null);

        if ($family !== 'manual') {
            $own = array_values(array_filter(
                $rates,
                fn (mixed $rate): bool => is_array($rate)
                    && $capabilities->providerFamily($this->rateString($rate, 'driver')) === $family,
            ));

            // The store sells through one provider at a time
            // (App\Support\ActiveProvider). A parcel sold with a previous
            // provider that never registered it may be re-quoted by the
            // current one; a registered parcel stays with its provider.
            if ($own !== [] || filled($shipment->external_reference)
                || $capabilities->sells(is_string($shipment->driver) ? $shipment->driver : null)) {
                $rates = $own;
            }
        }

        foreach ($rates as $rate) {
            if (! is_array($rate)) {
                continue;
            }

            if ($this->matchesPreviousRate($rate, $shipment)) {
                return $rate;
            }
        }

        $validRates = array_values(array_filter(
            $rates,
            fn (mixed $rate): bool => is_array($rate) && $this->rateCost($rate) > 0,
        ));

        usort($validRates, fn (array $left, array $right): int => $this->rateCost($left) <=> $this->rateCost($right));

        return $validRates[0] ?? null;
    }

    /**
     * @param  array<string, mixed>  $rate
     */
    private function matchesPreviousRate(array $rate, OrderShipment $shipment): bool
    {
        $carrierCode = $this->rateString($rate, 'carrier_code');
        $serviceCode = $this->rateString(['service_code' => SelectedRate::serviceCode($rate)], 'service_code') ?? $this->rateString($rate, 'id');

        if ($carrierCode === null || $serviceCode === null) {
            return false;
        }

        $previousService = (string) $shipment->service_code;

        return $carrierCode === (string) $shipment->carrier_code
            && ($serviceCode === $previousService || "{$carrierCode}:{$previousService}" === $serviceCode);
    }

    /**
     * @param  array<string, mixed>  $rate
     */
    private function rateCost(array $rate): int
    {
        return (int) (data_get($rate, 'amount')
            ?? data_get($rate, 'price')
            ?? data_get($rate, 'cost')
            ?? 0);
    }

    /**
     * @param  array<string, mixed>  $rate
     */
    private function rateString(array $rate, string $key): ?string
    {
        $value = data_get($rate, $key);

        return is_scalar($value) && $value !== '' ? (string) $value : null;
    }

    private function shipmentTotal(Order $order): int
    {
        $allShipments = OrderShipment::query()
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->get();

        return (int) $allShipments
            ->reject(static fn (OrderShipment $shipment): bool => strtolower(trim((string) $shipment->status)) === NormalizeShipmentStatus::CANCELLED
                || ShipmentMetadata::isSupersededByReship($shipment, $allShipments))
            ->sum(static fn (OrderShipment $shipment): int => ShipmentMetadata::effectiveCost($shipment, $allShipments));
    }

    private function updateOrderShippingTotal(Order $order, int $oldShippingTotal): int
    {
        $newShippingTotal = $this->shipmentTotal($order);

        if ($this->isFinanciallyFrozen($order)) {
            $variance = $newShippingTotal - $oldShippingTotal;

            if ($variance !== 0) {
                $metadata = $this->decodeMetadata($order->getAttribute('metadata'));
                $metadata['allocation_shipping_variance'] = [
                    'old_shipping_total' => $oldShippingTotal,
                    'new_shipping_total' => $newShippingTotal,
                    'variance' => $variance,
                    'recorded_at' => now()->toIso8601String(),
                ];

                $order->forceFill([
                    'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                ])->save();
            }

            return 0;
        }

        $oldPrice = (int) $order->price_amount;
        $newPrice = max(0, $oldPrice - $oldShippingTotal + $newShippingTotal);

        $order->update([
            'price_amount' => $newPrice,
        ]);

        return $newPrice - $oldPrice;
    }

    private function isFinanciallyFrozen(Order $order): bool
    {
        if (in_array($order->payment_status, [
            PaymentStatus::Paid,
            PaymentStatus::Authorized,
            PaymentStatus::PartiallyRefunded,
            PaymentStatus::Refunded,
        ], true)) {
            return true;
        }

        return PaymentTransaction::query()
            ->where('order_id', $order->id)
            ->whereIn('status', [TransactionStatus::Pending, TransactionStatus::Success])
            ->exists();
    }

    /**
     * @param  list<array{shipment_line_id: int, purchasable_type: string, purchasable_id: int, qty: int, from_inventory_id: int, to_inventory_id: int}>  $moves
     * @param  list<string>  $couriers  parcels whose courier was replaced (AllocationOverrideLog::courierChanges())
     */
    private function writeAuditLogs(Order $order, array $moves, ?User $actor, ?string $reason = null, int $priceDelta = 0, array $couriers = []): void
    {
        foreach (array_values($moves) as $index => $move) {
            DB::table('allocation_override_logs')->insert([
                'order_id' => $order->id,
                'user_id' => $actor?->id,
                'from_inventory_id' => $move['from_inventory_id'],
                'to_inventory_id' => $move['to_inventory_id'],
                'payload' => json_encode(array_filter([
                    'move' => $move,
                    'reason' => $reason,
                    'price_delta' => $index === 0 ? $priceDelta : 0,
                    'couriers' => $index === 0 && $couriers !== [] ? $couriers : null,
                ], static fn (mixed $v): bool => $v !== null), JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        }
    }

    private function allocationPlan(Order $order): AllocationPlan
    {
        $shipments = $this->activeShipments($order)
            ->map(fn (OrderShipment $shipment): ShipmentDraft => new ShipmentDraft(
                (int) $shipment->inventory_id,
                $this->shipmentLines($shipment),
            ))
            ->values()
            ->all();

        return new AllocationPlan($shipments);
    }

    /**
     * Active, non-cancelled, non-superseded shipments for an order.
     *
     * @return Collection<int, OrderShipment>
     */
    private function activeShipments(Order $order): Collection
    {
        $shipments = OrderShipment::query()
            ->with('lines')
            ->where('order_id', $order->id)
            ->where(static function ($query): void {
                $query->whereNull('status')
                    ->orWhereRaw('lower(status) != ?', [NormalizeShipmentStatus::CANCELLED]);
            })
            ->orderBy('id')
            ->get();

        return $shipments
            ->reject(static fn (OrderShipment $shipment): bool => ShipmentMetadata::isSupersededByReship($shipment, $shipments))
            ->values();
    }
}
