<?php

declare(strict_types=1);

use App\Actions\Orders\ClaimBankTransfer;
use App\Models\OrderPaymentProof;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;

/**
 * Bank transfers staff confirmed, one order each (ClaimBankTransfer).
 *
 * Run with every web and queue worker of the previous release stopped
 * (README "Upgrading: klaim mutasi bank"): those confirm transfers without
 * claims. The backfill hashes proof files stored before uploads were hashed
 * and claims the references and files staff already confirmed. It never
 * stops on a historical row it cannot reconcile; it logs it for finance to
 * check against the bank statement: a capture whose order was deleted, an
 * approved proof whose file is gone, and a reference or file that settled
 * two orders (the earlier order keeps the claim). Running it again changes
 * nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_claims')) {
            Schema::create('payment_claims', static function (Blueprint $table): void {
                $table->id();
                $table->string('kind', 20);
                $table->char('value', 64);
                $table->foreignId('order_id')->constrained(shopper_table('orders'))->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['kind', 'value']);
            });
        }

        $this->hashStoredProofs();
        $this->claimConfirmedTransfers();
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_claims');
    }

    private function hashStoredProofs(): void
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

        if ($gone !== []) {
            Log::warning('payment_claims backfill: approved proofs whose file is gone were not hashed; check their transfers against the bank statement.', ['proof_ids' => $gone]);
        }
    }

    private function claimConfirmedTransfers(): void
    {
        $orphans = [];
        $references = [];

        // Every manual capture is a transfer staff confirmed, verifier recorded
        // or not: confirming checkout's own reference promoted its opening
        // transaction, which carries none. A COD remittance is not one (one
        // courier remittance settles many orders); its capture says so.
        PaymentTransaction::query()
            ->where('driver', 'manual')
            ->where('type', TransactionType::Capture)
            ->where('status', TransactionStatus::Success)
            ->whereNotNull('reference')
            ->lazyById()
            ->each(function (PaymentTransaction $capture) use (&$orphans, &$references): void {
                if (data_get($capture->metadata, 'cod_remittance') !== null || ClaimBankTransfer::key((string) $capture->reference) === '') {
                    return;
                }

                if ($capture->order_id === null) {
                    $orphans[] = $capture->id;

                    return;
                }

                $this->claim(ClaimBankTransfer::REFERENCE, ClaimBankTransfer::referenceClaim((string) $capture->reference), (int) $capture->order_id, $references);
            });

        $files = [];

        OrderPaymentProof::query()
            ->where('status', OrderPaymentProof::STATUS_APPROVED)
            ->whereNotNull('sha256')
            ->lazyById()
            ->each(function (OrderPaymentProof $proof) use (&$files): void {
                $this->claim(ClaimBankTransfer::PROOF_FILE, (string) $proof->sha256, (int) $proof->order_id, $files);
            });

        if ($orphans !== []) {
            Log::warning('payment_claims backfill: manual captures without an order were not claimed; check their transfers against the bank statement.', ['transaction_ids' => $orphans]);
        }

        if ($references !== []) {
            Log::warning('payment_claims backfill: one bank reference settled more than one order.', ['conflicts' => $references]);
        }

        if ($files !== []) {
            Log::warning('payment_claims backfill: one proof image settled more than one order.', ['conflicts' => $files]);
        }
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
};
