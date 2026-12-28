<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderRefund;

#[Unguarded]
final class PaymentDispute extends Model
{
    public const TYPE_PAID_AFTER_CANCELLATION = 'paid_after_cancellation';

    public const TYPE_DOUBLE_PAYMENT = 'double_payment';

    public const TYPE_AMOUNT_MISMATCH = 'amount_mismatch';

    public const STATUS_OPEN = 'open';

    public const STATUS_INVESTIGATING = 'investigating';

    public const STATUS_RESOLVED_REFUNDED = 'resolved_refunded';

    public const STATUS_RESOLVED_APPLIED = 'resolved_applied';

    public const STATUS_DISMISSED = 'dismissed';

    protected $table = 'payment_disputes';

    /** What staff read on the order page and in the list of disputes. */
    public function typeLabel(): string
    {
        return match ($this->type) {
            self::TYPE_PAID_AFTER_CANCELLATION => 'Bayar Setelah Batal',
            self::TYPE_AMOUNT_MISMATCH => 'Selisih Nominal',
            self::TYPE_DOUBLE_PAYMENT => 'Pembayaran Ganda',
            default => ucfirst(str_replace('_', ' ', (string) $this->type)),
        };
    }

    /** What staff read on the order page. */
    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_OPEN => 'Terbuka',
            self::STATUS_INVESTIGATING => 'Sedang diperiksa',
            self::STATUS_RESOLVED_REFUNDED => 'Selesai, dana dikembalikan',
            self::STATUS_RESOLVED_APPLIED => 'Selesai, diterapkan ke pesanan',
            self::STATUS_DISMISSED => 'Ditutup',
            default => (string) $this->status,
        };
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /** @return BelongsTo<OrderRefund, $this> */
    public function refund(): BelongsTo
    {
        return $this->belongsTo(OrderRefund::class, 'order_refund_id');
    }

    /**
     * What the provider confirmed was paid. Null when it did not say: a
     * missing amount, 0, or the -1 a fractional gross_amount parses to.
     */
    public function verifiedAmount(): ?int
    {
        return $this->amount !== null && (int) $this->amount >= 1 ? (int) $this->amount : null;
    }

    /**
     * What its refund pays back unless staff enter it: the amount the provider
     * confirmed, when it is in the order's currency. Money paid in another
     * currency is no amount of the order's: staff enter what they sent back.
     */
    public function refundAmount(): ?int
    {
        return strtoupper((string) $this->currency_code) === strtoupper((string) $this->order?->currency_code)
            ? $this->verifiedAmount()
            : null;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'provider_payload' => 'array',
            'resolved_at' => 'datetime',
        ];
    }
}
