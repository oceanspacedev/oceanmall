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
    /** Whether a courier had a parcel when it was cancelled. */
    private const array MARKS = [ShipmentMetadata::WITHDRAWN_BEFORE_PICKUP_AT => true, ShipmentMetadata::CANCELLED_AFTER_PICKUP_AT => true];

    protected $guarded = [];

    /**
     * Puts what this copy changed onto the row as stored, under its lock. A
     * provider's answer, a webhook, a tracking sync and staff write the same
     * parcel, each from a copy read before a call that takes seconds: what
     * another of them stored meanwhile stays (merge()), a resi included, and
     * the parcel never goes back to an earlier status or out of a final one
     * (NormalizeShipmentStatus::shouldTransition()). This copy then reads as
     * stored.
     *
     * Only this save writes whether a cancelled parcel was withdrawn before a
     * courier collected it, so its order's cancel, then or later, knows its
     * units are still in the store (ReturnWithdrawnParcelStock). The save that
     * cancels the parcel records it; every other save keeps what is stored.
     */
    public function save(array $options = []): bool
    {
        if (! $this->exists || ! $this->isDirty()) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($options): bool {
            $stored = $this->holdStored();

            if (! $stored instanceof self) {
                return parent::save($options);
            }

            $read = $this->getOriginal();
            $changes = $this->only(array_keys($this->getDirty()));
            $landsOnClosed = self::cancelled($stored->status) && ShipmentMetadata::externalReference($stored) === null;

            $this->setRawAttributes([...$this->getAttributes(), ...$stored->getAttributes()], true);
            $this->forceFill(self::onto($stored, $changes, $read, $landsOnClosed));
            $this->mark(self::marks($this, $stored));
            $saved = parent::save($options);

            // Its provider answered a booking after the parcel was closed: a
            // provider holds it now, so it is open until that provider lets go.
            if ($landsOnClosed && self::cancelled($this->status) && ShipmentMetadata::externalReference($this) !== null
                && ! self::cancelled($changes['status'] ?? null)) {
                $this->forceFill(['status' => NormalizeShipmentStatus::PENDING])->mark([]);

                return parent::save($options);
            }

            return $saved;
        });
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $read  the attributes this copy was read with
     * @return array<string, mixed>
     */
    private static function onto(self $stored, array $changes, array $read, bool $landsOnClosed): array
    {
        $reopens = $landsOnClosed && filled($changes['external_reference'] ?? null);

        if (isset($changes['status']) && ! $reopens && ! NormalizeShipmentStatus::shouldTransition($stored->status, (string) $changes['status'])) {
            unset($changes['status']);
        }

        foreach (['awb', 'tracking_number'] as $resi) {
            if (array_key_exists($resi, $changes) && filled($stored->getAttribute($resi)) && (string) $stored->getAttribute($resi) !== (string) ($read[$resi] ?? '')) {
                unset($changes[$resi]);
            }
        }

        if (array_key_exists('metadata', $changes)) {
            $changes['metadata'] = self::merge((array) ($read['metadata'] ?? []), (array) $changes['metadata'], (array) $stored->metadata);
        }

        return $changes;
    }

    /**
     * What was changed from $read to $changed, made to $stored: a key this
     * copy left alone keeps what is stored. A list counts as one value.
     *
     * @param  array<array-key, mixed>  $read
     * @param  array<array-key, mixed>  $changed
     * @param  array<array-key, mixed>  $stored
     * @return array<array-key, mixed>
     */
    private static function merge(array $read, array $changed, array $stored): array
    {
        foreach (array_keys($read + $changed) as $key) {
            if (! array_key_exists($key, $changed)) {
                unset($stored[$key]);
            } elseif (! array_key_exists($key, $read) || $read[$key] !== $changed[$key]) {
                $stored[$key] = self::isMap($changed[$key]) && self::isMap($stored[$key] ?? null)
                    ? self::merge(self::isMap($read[$key] ?? null) ? $read[$key] : [], $changed[$key], $stored[$key])
                    : $changed[$key];
            }
        }

        return $stored;
    }

    private static function isMap(mixed $value): bool
    {
        return is_array($value) && ! array_is_list($value);
    }

    /** @return array<string, string> */
    private static function marks(self $parcel, self $stored): array
    {
        return match (true) {
            ! self::cancelled($parcel->status) => [],
            self::cancelled($stored->status) => array_intersect_key((array) $stored->metadata, self::MARKS),
            ParcelHandover::waitsForCourier($stored) => [ShipmentMetadata::WITHDRAWN_BEFORE_PICKUP_AT => now()->toIso8601String()],
            ParcelHandover::withCourier($stored) => [ShipmentMetadata::CANCELLED_AFTER_PICKUP_AT => now()->toIso8601String()],
            default => [],
        };
    }

    /** @param  array<string, string>  $marks */
    private function mark(array $marks): void
    {
        $metadata = [...array_diff_key((array) $this->metadata, self::MARKS), ...$marks];

        if ($metadata != (array) $this->metadata) {
            $this->metadata = $metadata;
        }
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
