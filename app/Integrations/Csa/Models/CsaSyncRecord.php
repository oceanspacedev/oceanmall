<?php

declare(strict_types=1);

namespace App\Integrations\Csa\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Shopper\Core\Models\Order;

/**
 * Outbox & audit record for each OceanMall order synced to CSA ERP.
 *
 * Stores the exact identifiers returned by CSA (`csa_customer_id`, `pos_reference`,
 * `csa_document_number`) because CSA's `action:cancel` requires all three to match.
 *
 * @property int $id
 * @property int $order_id
 * @property string $api_type
 * @property string $document_kind
 * @property string $pos_reference
 * @property string $status
 * @property int $attempts
 * @property string|null $csa_site_id
 * @property string|null $csa_customer_id
 * @property string|null $csa_customer_name
 * @property string|null $csa_warehouse_id
 * @property string|null $csa_document_number
 * @property string|null $last_action
 * @property int|null $last_http_status
 * @property string|null $last_error
 * @property array<string, mixed>|null $request_payload
 * @property array<string, mixed>|null $response_payload
 * @property Carbon|null $synced_at
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $last_attempted_at
 */
final class CsaSyncRecord extends Model
{
    public const API_BJUAL = 'bjual_x';

    public const API_BSO = 'bso_x';

    public const KIND_SALE = 'sale';

    public const KIND_RETURN = 'return';

    public const STALE_PROCESSING_SECONDS = 120;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_SYNCED = 'synced';

    public const STATUS_CANCEL_PENDING = 'cancel_pending';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCEL_FAILED = 'cancel_failed';

    protected $table = 'csa_sync_records';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'last_http_status' => 'integer',
            'request_payload' => 'array',
            'response_payload' => 'array',
            'synced_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'last_attempted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function isSynced(): bool
    {
        return $this->status === self::STATUS_SYNCED && filled($this->csa_document_number);
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    public function isReturn(): bool
    {
        return $this->document_kind === self::KIND_RETURN
            || str_starts_with((string) $this->document_kind, 'rma-');
    }

    public function isStaleProcessing(): bool
    {
        if ($this->status !== self::STATUS_PROCESSING || filled($this->csa_document_number)) {
            return false;
        }

        $since = $this->last_attempted_at ?? $this->updated_at;

        return $since === null || $since->lte(now()->subSeconds(self::STALE_PROCESSING_SECONDS));
    }

    public function canCancel(): bool
    {
        return in_array($this->status, [self::STATUS_SYNCED, self::STATUS_CANCEL_PENDING, self::STATUS_CANCEL_FAILED], true)
            && filled($this->csa_customer_id)
            && filled($this->csa_document_number)
            && filled($this->pos_reference);
    }

    public function canPush(): bool
    {
        if (filled($this->csa_document_number)) {
            return false;
        }

        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_FAILED], true)
            || $this->isStaleProcessing();
    }

    public function canReconcile(): bool
    {
        return ! $this->isSynced()
            && ! $this->isCancelled()
            && ! filled($this->csa_document_number);
    }
}
