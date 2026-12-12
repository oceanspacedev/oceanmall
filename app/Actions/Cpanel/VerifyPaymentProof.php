<?php

declare(strict_types=1);

namespace App\Actions\Cpanel;

use App\Actions\Account\UploadPaymentProof;
use App\Actions\Notify\NotifyOrderCustomer;
use App\Actions\Orders\ClaimBankTransfer;
use App\Actions\Orders\MarkOrderPaid;
use App\Enums\OrderNotificationType;
use App\Models\OrderNote;
use App\Models\OrderPaymentProof;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;

final readonly class VerifyPaymentProof
{
    public function __construct(
        private MarkOrderPaid $markOrderPaid,
        private ClaimBankTransfer $claimBankTransfer,
        private UploadPaymentProof $uploadPaymentProof,
        private NotifyOrderCustomer $notifyOrderCustomer,
    ) {}

    public function approve(
        OrderPaymentProof $proof,
        User $actor,
        ?int $verifiedAmount = null,
        ?string $bankReference = null,
        ?string $notes = null,
    ): OrderPaymentProof {
        return DB::transaction(function () use ($proof, $actor, $verifiedAmount, $bankReference, $notes): OrderPaymentProof {
            $proof = OrderPaymentProof::query()->lockForUpdate()->findOrFail($proof->id);

            if ($proof->status === OrderPaymentProof::STATUS_APPROVED) {
                return $proof;
            }

            if ($proof->status !== OrderPaymentProof::STATUS_PENDING) {
                throw new RuntimeException('Bukti transfer sudah ditinjau.');
            }

            $order = Order::query()->lockForUpdate()->findOrFail($proof->order_id);

            if (MarkOrderPaid::holdsCapture($order)) {
                throw new RuntimeException('Pesanan sudah lunas. Bukti transfer tambahan tidak dapat disetujui.');
            }

            // MarkOrderPaid answers cancelled_order for a full refund too, but this order is still open.
            if ($order->payment_status === PaymentStatus::Refunded && $order->status !== OrderStatus::Cancelled) {
                throw new RuntimeException('Pembayaran pesanan sudah dikembalikan penuh sehingga bukti bayar tidak dapat disetujui.');
            }

            if (MarkOrderPaid::isClosed($order)) {
                throw new RuntimeException('Pesanan sudah dibatalkan sehingga bukti bayar tidak dapat disetujui.');
            }

            $confirmedAmount = $verifiedAmount ?? $proof->transfer_amount ?? (int) $order->price_amount;
            $ref = ClaimBankTransfer::reference($bankReference, $order);
            $this->claimBankTransfer->handle($order, $ref, $proof);

            $outcome = $this->markOrderPaid->handle(
                order: $order,
                driver: 'manual',
                reference: $ref,
                confirmedAmount: $confirmedAmount,
                transactionMetadata: array_filter([
                    'verified_by' => $actor->id,
                    'proof_id' => $proof->id,
                    'notes' => $notes,
                ], static fn (mixed $v): bool => $v !== null && $v !== ''),
            );

            if ($outcome !== MarkOrderPaid::HANDLED) {
                throw new RuntimeException($outcome === MarkOrderPaid::AMOUNT_MISMATCH
                    ? 'Nominal transfer yang diverifikasi tidak cocok dengan total tagihan pesanan.'
                    : 'Pesanan sudah lunas atau dibatalkan sehingga bukti bayar tidak dapat disetujui.');
            }

            $tx = PaymentTransaction::query()
                ->where('order_id', $order->id)
                ->where('driver', 'manual')
                ->where('reference', $ref)
                ->where('type', TransactionType::Capture)
                ->where('status', TransactionStatus::Success)
                ->latest('id')
                ->first();

            $proof->forceFill([
                'status' => OrderPaymentProof::STATUS_APPROVED,
                'verified_by' => $actor->id,
                'verified_at' => now(),
                'verification_notes' => $notes !== null ? trim($notes) : null,
                'payment_transaction_id' => $tx?->id,
            ])->save();

            OrderNote::query()->create([
                'order_id' => $order->id,
                'user_id' => $actor->id,
                'type' => OrderNote::TYPE_AUDIT,
                'body' => sprintf(
                    'Bukti transfer #%d disetujui oleh %s (%s, Ref: %s).',
                    $proof->id,
                    $actor->full_name ?: $actor->email,
                    shopper_money_format($confirmedAmount, (string) $order->currency_code),
                    $ref,
                ),
                'metadata' => ['proof_id' => $proof->id, 'reference' => $ref],
            ]);

            return $proof->refresh();
        });
    }

    public function reject(OrderPaymentProof $proof, User $actor, string $reason): OrderPaymentProof
    {
        return DB::transaction(function () use ($proof, $actor, $reason): OrderPaymentProof {
            $proof = OrderPaymentProof::query()->lockForUpdate()->findOrFail($proof->id);

            if ($proof->status !== OrderPaymentProof::STATUS_PENDING) {
                return $proof;
            }

            $cleanReason = trim($reason) !== '' ? trim($reason) : 'Bukti transfer tidak valid / nominal tidak sesuai.';

            $proof->forceFill([
                'status' => OrderPaymentProof::STATUS_REJECTED,
                'verified_by' => $actor->id,
                'verified_at' => now(),
                'verification_notes' => $cleanReason,
            ])->save();

            OrderNote::query()->create([
                'order_id' => $proof->order_id,
                'user_id' => $actor->id,
                'type' => OrderNote::TYPE_AUDIT,
                'body' => sprintf('Bukti transfer #%d ditolak: %s', $proof->id, $cleanReason),
                'metadata' => ['proof_id' => $proof->id, 'reason' => $cleanReason],
            ]);

            // Only while the buyer can still act on it: a stray proof of an
            // order already paid or cancelled changes nothing for them. Locked
            // (after the proof, as approve does) so a payment committing now
            // is seen before deciding.
            $order = Order::query()->lockForUpdate()->findOrFail($proof->order_id);

            if ($this->uploadPaymentProof->canUpload($order)) {
                $this->notifyOrderCustomer->handle(
                    $order,
                    OrderNotificationType::ProofRejected,
                    'payment_proof:'.$proof->id,
                    ['reason' => $cleanReason],
                );
            }

            return $proof->refresh();
        });
    }
}
