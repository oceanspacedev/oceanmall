<?php

declare(strict_types=1);

namespace App\Actions\Cpanel;

use App\Models\OrderNote;
use App\Models\PaymentDispute;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class DismissPaymentDispute
{
    /**
     * Closes an open dispute without a refund. False when it was already
     * settled: a refunded dispute keeps its refund resolution.
     */
    public function handle(PaymentDispute $dispute, User $actor, string $notes): bool
    {
        return DB::transaction(static function () use ($dispute, $actor, $notes): bool {
            $locked = PaymentDispute::query()->lockForUpdate()->findOrFail($dispute->id);

            if ($locked->status !== PaymentDispute::STATUS_OPEN) {
                return false;
            }

            $locked->forceFill([
                'status' => PaymentDispute::STATUS_DISMISSED,
                'resolved_by' => $actor->id,
                'resolved_at' => now(),
                'resolution_notes' => $notes,
            ])->save();

            if ($locked->order_id !== null) {
                OrderNote::query()->create([
                    'order_id' => $locked->order_id,
                    'user_id' => $actor->id,
                    'type' => OrderNote::TYPE_AUDIT,
                    'body' => sprintf('Sengketa #%d (%s) ditutup: %s', $locked->id, $locked->type, $notes),
                ]);
            }

            return true;
        });
    }
}
