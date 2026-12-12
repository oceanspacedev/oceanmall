<?php

declare(strict_types=1);

use App\Actions\Orders\ClaimBankTransfer;
use App\Models\OrderPaymentProof;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;

/**
 * Bank transfers staff confirmed, one order each (ClaimBankTransfer).
 *
 * Run with every web and queue worker of the previous release stopped
 * (README "Upgrading: klaim mutasi bank"): those confirm transfers without
 * claims. The backfill hashes proof files stored before uploads were hashed
 * and claims the references and files staff already confirmed, also the
 * reference of a capture whose order was deleted: a claim outlives its
 * order. It never stops on a historical row it cannot reconcile; it logs it
 * for finance to check against the bank statement: a capture whose order
 * was deleted, an approved proof whose file is gone or unreadable (it stays
 * unhashed until a run can read it), and a reference or file
 * that settled two orders (the earlier capture keeps the claim). Running it
 * again changes nothing.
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
                $table->foreignId('order_id')->nullable()->constrained(shopper_table('orders'))->nullOnDelete();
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
        $unread = [];

        OrderPaymentProof::query()
            ->whereNull('sha256')
            ->whereIn('status', [OrderPaymentProof::STATUS_PENDING, OrderPaymentProof::STATUS_APPROVED])
            ->lazyById()
            ->each(static function (OrderPaymentProof $proof) use (&$unread): void {
                $sha256 = ClaimBankTransfer::fileDigest($proof);

                if ($sha256 !== null) {
                    $proof->forceFill(['sha256' => $sha256])->save();
                } elseif ($proof->status === OrderPaymentProof::STATUS_APPROVED) {
                    $unread[] = $proof->id;
                }
            });

        if ($unread !== []) {
            Log::warning('payment_claims backfill: approved proofs whose file is gone or unreadable were not hashed; check their transfers against the bank statement, and run the backfill again once a file can be read.', ['proof_ids' => $unread]);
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
                }

                $this->claim(ClaimBankTransfer::REFERENCE, ClaimBankTransfer::referenceClaim((string) $capture->reference), $capture->order_id, $references);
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
            Log::warning('payment_claims backfill: manual captures without an order claimed their reference; check their transfers against the bank statement.', ['transaction_ids' => $orphans]);
        }

        if ($references !== []) {
            Log::warning('payment_claims backfill: one bank reference settled more than one order.', ['conflicts' => $references]);
        }

        if ($files !== []) {
            Log::warning('payment_claims backfill: one proof image settled more than one order.', ['conflicts' => $files]);
        }
    }

    /** @param  array<int, int|null>  $conflicts  order id => order that holds the claim, null for a capture without one */
    private function claim(string $kind, string $value, ?int $orderId, array &$conflicts): void
    {
        $claimed = DB::table('payment_claims')->insertOrIgnore([
            'kind' => $kind,
            'value' => $value,
            'order_id' => $orderId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($claimed === 1 || $orderId === null) {
            return;
        }

        $holder = DB::table('payment_claims')->where('kind', $kind)->where('value', $value)->value('order_id');

        if ($holder === null || (int) $holder !== $orderId) {
            $conflicts[$orderId] = $holder === null ? null : (int) $holder;
        }
    }
};
