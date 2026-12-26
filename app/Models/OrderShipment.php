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
     * A save that cancels the parcel records whether it was withdrawn before
     * a courier collected it, so its order's cancel, then or later, knows its
     * units are still in the store (ReturnWithdrawnParcelStock). It judges the
     * row as stored, under its lock: the copy being saved may have been read
     * before a pickup scan that another process wrote while a provider's
     * cancel call was in flight.
     */
    public function save(array $options = []): bool
    {
        if (! $this->exists || ! $this->isDirty('status') || strtolower(trim((string) $this->status)) !== NormalizeShipmentStatus::CANCELLED) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($options): bool {
            $before = self::query()->lockForUpdate()->find($this->getKey())
                ?? (clone $this)->setRawAttributes($this->getRawOriginal());
            $metadata = (array) ($this->isDirty('metadata') ? $this->metadata : $before->metadata);
            $keys = array_flip([ShipmentMetadata::WITHDRAWN_BEFORE_PICKUP_AT, ShipmentMetadata::CANCELLED_AFTER_PICKUP_AT]);
            $now = now()->toIso8601String();
            $found = match (true) {
                strtolower(trim((string) $before->status)) === NormalizeShipmentStatus::CANCELLED => array_intersect_key((array) $before->metadata, $keys),
                ParcelHandover::waitsForCourier($before) => [ShipmentMetadata::WITHDRAWN_BEFORE_PICKUP_AT => $now],
                ParcelHandover::withCourier($before) => [ShipmentMetadata::CANCELLED_AFTER_PICKUP_AT => $now],
                default => [],
            };

            if ($found !== [] || array_intersect_key($metadata, $keys) !== []) {
                $this->metadata = [...array_diff_key($metadata, $keys), ...$found];
            }

            return parent::save($options);
        });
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
