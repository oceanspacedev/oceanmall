<?php

declare(strict_types=1);

use App\Actions\Orders\ClaimBankTransfer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;

/**
 * Punctuation stopped counting in a mutation reference (ClaimBankTransfer::key()):
 * QA.ADMINA.MUT.0001 is QA-ADMINA-MUT-0001. Claims written before dropped
 * only spaces, so this claims every transfer staff confirmed under its
 * reference without punctuation. Safe beside the previous release: its
 * workers keep claiming the old form, which this release claims as well.
 * A transfer one of them confirms after this ran is claimed by running it
 * again once they are stopped (docs/deployment.md). It logs references that
 * settled two orders (the earlier capture keeps the claim) and never stops on
 * them. Running it again changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $conflicts = [];

        PaymentTransaction::query()
            ->where('driver', 'manual')
            ->where('type', TransactionType::Capture)
            ->where('status', TransactionStatus::Success)
            ->whereNotNull('reference')
            ->lazyById()
            ->each(static function (PaymentTransaction $capture) use (&$conflicts): void {
                $reference = (string) $capture->reference;

                if (data_get($capture->metadata, 'cod_remittance') !== null || ClaimBankTransfer::key($reference) === '') {
                    return;
                }

                $value = ClaimBankTransfer::referenceClaim($reference);
                $claimed = DB::table('payment_claims')->insertOrIgnore([
                    'kind' => ClaimBankTransfer::REFERENCE,
                    'value' => $value,
                    'order_id' => $capture->order_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if ($claimed === 1 || $capture->order_id === null) {
                    return;
                }

                $holder = DB::table('payment_claims')->where('kind', ClaimBankTransfer::REFERENCE)->where('value', $value)->value('order_id');
                $holder = $holder === null ? null : (int) $holder;

                if ($holder !== (int) $capture->order_id) {
                    $conflicts[(int) $capture->order_id] = $holder;
                }
            });

        if ($conflicts !== []) {
            Log::warning('payment_claims punctuation backfill: one bank reference settled more than one order.', ['conflicts' => $conflicts]);
        }
    }

    public function down(): void
    {
        // A claim is never released (ClaimBankTransfer).
    }
};
