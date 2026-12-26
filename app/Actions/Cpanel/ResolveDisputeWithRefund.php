<?php

declare(strict_types=1);

namespace App\Actions\Cpanel;

use App\Actions\Orders\RecordOrderRefund;
use App\Models\PaymentDispute;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderRefund;

final readonly class ResolveDisputeWithRefund
{
    public function __construct(private RecordOrderRefund $recordOrderRefund) {}

    /**
     * Books the dispute's refund and settles the dispute in one transaction.
     * Null when the dispute is no longer open: nothing is booked.
     *
     * @param  int|null  $enteredAmount  staff-entered refund, used when the dispute names no amount in the order's currency
     */
    public function handle(PaymentDispute $dispute, User $actor, ?int $enteredAmount, string $reference, string $notes): ?OrderRefund
    {
        return DB::transaction(function () use ($dispute, $actor, $enteredAmount, $reference, $notes): ?OrderRefund {
            $locked = PaymentDispute::query()->lockForUpdate()->findOrFail($dispute->id);

            if ($locked->status !== PaymentDispute::STATUS_OPEN || ! $locked->order instanceof Order) {
                return null;
            }

            $amount = $locked->refundAmount() ?? $enteredAmount ?? throw new RuntimeException('Nominal refund wajib diisi.');

            $refund = $this->recordOrderRefund->handle(
                order: $locked->order,
                amount: $amount,
                reason: 'Penyelesaian sengketa '.$locked->type.' (ref: '.$locked->reference.')',
                actor: $actor,
                method: 'manual_bank_transfer',
                reference: $reference,
                dispute: $locked,
            );

            $locked->forceFill([
                'status' => PaymentDispute::STATUS_RESOLVED_REFUNDED,
                'resolved_by' => $actor->id,
                'resolved_at' => now(),
                'order_refund_id' => $refund->id,
                'resolution_notes' => $notes,
            ])->save();

            return $refund;
        });
    }
}
