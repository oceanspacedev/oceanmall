<?php

declare(strict_types=1);

namespace App\Models;

use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Shipping\ParcelHandover;
use App\Shipping\ShipmentMetadata;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;

final class OrderShipment extends Model
{
    protected $guarded = [];

    /**
     * Only this save writes whether a cancelled parcel was withdrawn before a
     * courier collected it, so its order's cancel, then or later, knows its
     * units are still in the store (ReturnWithdrawnParcelStock). The save that
     * cancels the parcel records it; every other save keeps what is stored,
     * whatever the copy being saved carries. It judges the row as stored,
     * under its lock: the copy may have been read before a pickup scan, or
     * before the cancel, that another process wrote meanwhile.
     */
    public function save(array $options = []): bool
    {
        if (! $this->exists || ! $this->isDirty(['status', 'metadata'])) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($options): bool {
            $stored = $this->holdStored() ?? (clone $this)->setRawAttributes($this->getRawOriginal());
            $keys = array_flip([ShipmentMetadata::WITHDRAWN_BEFORE_PICKUP_AT, ShipmentMetadata::CANCELLED_AFTER_PICKUP_AT]);
            $now = now()->toIso8601String();
            $marks = match (true) {
                ! self::cancelled($this->isDirty('status') ? $this->status : $stored->status) => [],
                self::cancelled($stored->status) => array_intersect_key((array) $stored->metadata, $keys),
                ParcelHandover::waitsForCourier($stored) => [ShipmentMetadata::WITHDRAWN_BEFORE_PICKUP_AT => $now],
                ParcelHandover::withCourier($stored) => [ShipmentMetadata::CANCELLED_AFTER_PICKUP_AT => $now],
                default => [],
            };
            $metadata = [
                ...array_diff_key((array) ($this->isDirty('metadata') ? $this->metadata : $stored->metadata), $keys),
                ...$marks,
                ...array_intersect_key((array) $stored->metadata, [ShipmentMetadata::CANCEL_FOUND_NO_BOOKING_AT => true]),
            ];

            if ($this->isDirty('metadata') || $metadata != (array) $stored->metadata) {
                $this->metadata = $metadata;
            }

            return parent::save($options);
        });
    }

    /**
     * Cancels a parcel nobody outside the store has. Its row is read again
     * under its lock: one that got a provider booking or a resi since this
     * copy was read stays open, for only its provider can withdraw it.
     */
    public function closeUnbooked(): void
    {
        $this->getConnection()->transaction(function (): void {
            $stored = $this->holdStored();

            if (! $stored instanceof self
                || in_array(strtolower(trim((string) $stored->status)), [NormalizeShipmentStatus::CANCELLED, NormalizeShipmentStatus::DELIVERED], true)
                || $stored->isBooked()) {
                return;
            }

            $stored->forceFill(['status' => NormalizeShipmentStatus::CANCELLED])->save();
        });
    }

    /**
     * The cancel of its order found no booking to withdraw; false when there
     * is one. The row's lock settles who withdraws a booking that is on its
     * way: one that landed before this, the cancel; one that lands later, the
     * process that asked for it (ShipmentFulfillment::run()). Never both.
     */
    public function recordNoBookingToWithdraw(): bool
    {
        return $this->getConnection()->transaction(function (): bool {
            $stored = $this->holdStored();

            if (! $stored instanceof self || $stored->isBooked()) {
                return false;
            }

            $stored->forceFill(['metadata' => [
                ...(array) $stored->metadata,
                ShipmentMetadata::CANCEL_FOUND_NO_BOOKING_AT => now()->toIso8601String(),
            ]])->save();

            return true;
        });
    }

    /** Its row as stored, under the lock an update of it takes; call it in a transaction. */
    public function holdStored(): ?self
    {
        return self::query()->lock($this->getConnection()->getDriverName() === 'pgsql' ? 'for no key update' : true)->find($this->getKey());
    }

    /** Whether a provider holds a booking of it, or a resi stands for it. */
    public function isBooked(): bool
    {
        return ShipmentMetadata::externalReference($this) !== null
            || trim((string) ($this->awb ?: $this->tracking_number)) !== '';
    }

    private static function cancelled(mixed $status): bool
    {
        return strtolower(trim((string) $status)) === NormalizeShipmentStatus::CANCELLED;
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * @return BelongsTo<Inventory, $this>
     */
    public function inventory(): BelongsTo
    {
        return $this->belongsTo(Inventory::class, 'inventory_id');
    }

    /**
     * @return HasMany<OrderShipmentLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(OrderShipmentLine::class);
    }

    protected function casts(): array
    {
        return [
            'cost' => 'integer',
            'metadata' => 'array',
        ];
    }
}
