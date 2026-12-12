<?php

declare(strict_types=1);

use App\Actions\Orders\ClaimBankTransfer;
use App\Models\OrderPaymentProof;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Shopper\Payment\Models\PaymentTransaction;

/**
 * Bank transfers staff confirmed, one order each (ClaimBankTransfer).
 * Expand-only.
 *
 * Web workers of the previous release confirm transfers without claiming
 * them until the deploy replaced them all. On a store that already took
 * manual payments this pauses manual confirmations; `php artisan
 * payments:claim-transfers`, run once no old worker is left, claims what
 * was confirmed before and reopens them (README "Upgrading: klaim mutasi
 * bank").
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

        if (PaymentTransaction::query()->where('driver', 'manual')->exists() || OrderPaymentProof::query()->exists()) {
            ClaimBankTransfer::pause();
        }
    }

    public function down(): void
    {
        ClaimBankTransfer::resume();
        Schema::dropIfExists('payment_claims');
    }
};
