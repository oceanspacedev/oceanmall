<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Orders\ClaimBankTransfer;
use App\Models\OrderPaymentProof;
use App\Support\OrderPaymentType;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Shopper\Core\Models\Order;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;

/**
 * The upgrade step of payment_claims, run once no web worker of the
 * previous release is left: hashes proof files stored before uploads were
 * hashed, claims the references and files staff already confirmed, then
 * reopens manual confirmations (ClaimBankTransfer::pause()). Safe to run
 * again.
 *
 * It logs what it cannot reconcile, for finance to check against the bank
 * statement: an approved proof whose file is gone, and a reference or file
 * that already settled two orders (the earlier order keeps the claim).
 */
final class ClaimConfirmedTransfers extends Command
{
    protected $signature = 'payments:claim-transfers';

    protected $description = 'Claim the bank transfers staff confirmed before payment claims, then reopen manual confirmations (run after every old web worker stopped)';

    public function handle(): int
    {
        $gone = $this->hashStoredProofs();
        [$references, $files] = $this->claimConfirmedTransfers();

        if ($gone !== []) {
            Log::warning('payment_claims backfill: approved proofs whose file is gone were not hashed; check their transfers against the bank statement.', ['proof_ids' => $gone]);
        }

        if ($references !== []) {
            Log::warning('payment_claims backfill: one bank reference settled more than one order.', ['conflicts' => $references]);
        }

        if ($files !== []) {
            Log::warning('payment_claims backfill: one proof image settled more than one order.', ['conflicts' => $files]);
        }

        ClaimBankTransfer::resume();

        $this->info(sprintf(
            'Manual confirmations are open. To check against the bank statement: %d approved proofs without a file, %d orders settled by a reference another order holds, %d by a file another order holds (see the log).',
            count($gone),
            count($references),
            count($files),
        ));

        return self::SUCCESS;
    }

    /** @return list<int> approved proofs whose file is gone */
    private function hashStoredProofs(): array
    {
        $gone = [];

        OrderPaymentProof::query()
            ->whereNull('sha256')
            ->whereIn('status', [OrderPaymentProof::STATUS_PENDING, OrderPaymentProof::STATUS_APPROVED])
            ->lazyById()
            ->each(static function (OrderPaymentProof $proof) use (&$gone): void {
                $disk = Storage::disk($proof->disk);

                if ($disk->exists($proof->path)) {
                    $proof->forceFill(['sha256' => hash('sha256', (string) $disk->get($proof->path))])->save();
                } elseif ($proof->status === OrderPaymentProof::STATUS_APPROVED) {
                    $gone[] = $proof->id;
                }
            });

        return $gone;
    }

    /** @return array{array<int, int>, array<int, int>} order id => order holding the claim, for references and files */
    private function claimConfirmedTransfers(): array
    {
        $references = [];

        // Every manual capture is a transfer staff confirmed, verifier recorded
        // or not: confirming checkout's own reference promoted its opening
        // transaction, which carries none. A COD remittance is not one: one
        // courier remittance settles many orders.
        PaymentTransaction::query()
            ->with('order.paymentMethod')
            ->where('driver', 'manual')
            ->where('type', TransactionType::Capture)
            ->where('status', TransactionStatus::Success)
            ->whereNotNull('reference')
            ->lazyById()
            ->each(function (PaymentTransaction $capture) use (&$references): void {
                $codRemittance = data_get($capture->metadata, 'cod_remittance') !== null
                    || ($capture->order instanceof Order && OrderPaymentType::isCod($capture->order));

                if (! $codRemittance && ClaimBankTransfer::key((string) $capture->reference) !== '') {
                    $this->claim(ClaimBankTransfer::REFERENCE, ClaimBankTransfer::referenceClaim((string) $capture->reference), (int) $capture->order_id, $references);
                }
            });

        $files = [];

        OrderPaymentProof::query()
            ->where('status', OrderPaymentProof::STATUS_APPROVED)
            ->whereNotNull('sha256')
            ->lazyById()
            ->each(function (OrderPaymentProof $proof) use (&$files): void {
                $this->claim(ClaimBankTransfer::PROOF_FILE, (string) $proof->sha256, (int) $proof->order_id, $files);
            });

        return [$references, $files];
    }

    /** @param  array<int, int>  $conflicts  order id => order that holds the claim */
    private function claim(string $kind, string $value, int $orderId, array &$conflicts): void
    {
        $claimed = DB::table('payment_claims')->insertOrIgnore([
            'kind' => $kind,
            'value' => $value,
            'order_id' => $orderId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($claimed === 1) {
            return;
        }

        $holder = (int) DB::table('payment_claims')->where('kind', $kind)->where('value', $value)->value('order_id');

        if ($holder !== $orderId) {
            $conflicts[$orderId] = $holder;
        }
    }
}
