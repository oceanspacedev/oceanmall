<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;

#[Unguarded]
final class OrderReturnRequest extends Model
{
    public const STATUS_REQUESTED = 'requested';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_RECEIVED = 'received';

    public const STATUS_RESTOCKED = 'restocked';

    public const STATUS_REFUNDED = 'refunded';

    /**
     * Where a return may go next. Rejected and refunded are final; restocking
     * an already restocked return is a no-op (ProcessReturnRequest::restock()).
     *
     * @var array<string, list<string>>
     */
    private const TRANSITIONS = [
        self::STATUS_REQUESTED => [self::STATUS_APPROVED, self::STATUS_REJECTED],
        self::STATUS_APPROVED => [self::STATUS_RESTOCKED, self::STATUS_REFUNDED],
        self::STATUS_RESTOCKED => [self::STATUS_REFUNDED],
    ];

    protected $table = 'order_return_requests';

    public function canMoveTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    /** What staff read on the order page and in the list of returns. */
    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_REQUESTED => 'Baru',
            self::STATUS_APPROVED => 'Disetujui',
            self::STATUS_REJECTED => 'Ditolak',
            self::STATUS_RECEIVED => 'Diterima toko',
            self::STATUS_RESTOCKED => 'Sudah Restock',
            self::STATUS_REFUNDED => 'Selesai Refund',
            default => (string) $this->status,
        };
    }

    /**
     * Storage disk holding this return's evidence files (defaults to 'local'
     * for legacy records created before configurable private/S3 storage).
     */
    public function evidenceDisk(): string
    {
        $disk = $this->evidence_disk;

        return is_string($disk) && $disk !== '' ? $disk : 'local';
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /** @return BelongsTo<User, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** @return BelongsTo<Inventory, $this> */
    public function restockInventory(): BelongsTo
    {
        return $this->belongsTo(Inventory::class, 'restock_inventory_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'items' => 'array',
            'evidence_paths' => 'array',
            'reviewed_at' => 'datetime',
            'received_at' => 'datetime',
            'restocked_at' => 'datetime',
        ];
    }
}
