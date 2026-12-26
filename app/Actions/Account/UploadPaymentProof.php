<?php

declare(strict_types=1);

namespace App\Actions\Account;

use App\Models\OrderNote;
use App\Models\OrderPaymentProof;
use App\Models\User;
use App\Support\OrderPaymentType;
use App\Support\StorageDisk;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;
use Throwable;

final class UploadPaymentProof
{
    public const int MAX_PENDING_PER_ORDER = 5;

    /**
     * The most order_payment_proofs.transfer_amount holds on every database
     * (a signed integer on PostgreSQL): more is a typo, never a transfer,
     * and the insert would fail. A larger overpayment is no case to serve.
     */
    public const int MAX_TRANSFER_AMOUNT = 2_147_483_647;

    public function canUpload(Order $order): bool
    {
        if (! OrderPaymentType::isManualBankTransfer($order)) {
            return false;
        }

        if ($order->payment_status !== PaymentStatus::Pending) {
            return false;
        }

        return ! in_array($order->status, [OrderStatus::Cancelled, OrderStatus::Completed, OrderStatus::Archived], true);
    }

    public function handle(
        Order $order,
        User $customer,
        UploadedFile $file,
        ?string $senderName = null,
        ?string $senderBank = null,
        ?int $transferAmount = null,
        ?string $notes = null,
    ): OrderPaymentProof {
        if ((int) $order->customer_id !== (int) $customer->id) {
            abort(403);
        }

        if (! $this->canUpload($order)) {
            throw ValidationException::withMessages([
                'proof' => __('Pesanan ini tidak memerlukan atau tidak dapat menerima unggahan bukti transfer.'),
            ]);
        }

        $disk = StorageDisk::private();
        $sha256 = hash_file('sha256', $file->getRealPath()) ?: null;
        $path = $file->store('payment-proofs/'.$order->id, StorageDisk::privateStoreOptions($disk));

        try {
            return DB::transaction(function () use ($order, $customer, $file, $disk, $path, $sha256, $senderName, $senderBank, $transferAmount, $notes): OrderPaymentProof {
                $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

                if (! $this->canUpload($locked)) {
                    throw ValidationException::withMessages([
                        'proof' => __('Pesanan ini tidak memerlukan atau tidak dapat menerima unggahan bukti transfer.'),
                    ]);
                }

                $pendingCount = OrderPaymentProof::query()
                    ->where('order_id', $locked->id)
                    ->where('status', OrderPaymentProof::STATUS_PENDING)
                    ->count();

                if ($pendingCount >= self::MAX_PENDING_PER_ORDER) {
                    throw ValidationException::withMessages([
                        'proof' => __('Terlalu banyak bukti transfer menunggu verifikasi untuk pesanan ini.'),
                    ]);
                }

                $proof = OrderPaymentProof::query()->create([
                    'order_id' => $locked->id,
                    'user_id' => $customer->id,
                    'disk' => $disk,
                    'path' => $path,
                    'original_name' => $file->getClientOriginalName(),
                    'mime_type' => $file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream',
                    'size' => (int) $file->getSize(),
                    'sha256' => $sha256,
                    'sender_name' => $senderName !== null ? trim($senderName) : null,
                    'sender_bank' => $senderBank !== null ? trim($senderBank) : null,
                    'transfer_amount' => $transferAmount,
                    'transferred_at' => now(),
                    'notes' => $notes !== null ? trim($notes) : null,
                    'status' => OrderPaymentProof::STATUS_PENDING,
                ]);

                OrderNote::query()->create([
                    'order_id' => $locked->id,
                    'user_id' => $customer->id,
                    'type' => OrderNote::TYPE_AUDIT,
                    'body' => sprintf(
                        'Pelanggan mengunggah bukti transfer #%d (%s).',
                        $proof->id,
                        $senderBank ? trim($senderBank).' — '.trim((string) $senderName) : 'Menunggu verifikasi Finance',
                    ),
                    'metadata' => ['payment_proof_id' => $proof->id],
                ]);

                return $proof;
            });
        } catch (Throwable $e) {
            if (is_string($path) && $path !== '') {
                Storage::disk($disk)->delete($path);
            }

            throw $e;
        }
    }
}
