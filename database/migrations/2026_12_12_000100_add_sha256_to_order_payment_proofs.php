<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('order_payment_proofs', 'sha256')) {
            return;
        }

        Schema::table('order_payment_proofs', static function (Blueprint $table): void {
            $table->char('sha256', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('order_payment_proofs', 'sha256')) {
            return;
        }

        Schema::table('order_payment_proofs', static function (Blueprint $table): void {
            $table->dropIndex(['sha256']);
            $table->dropColumn('sha256');
        });
    }
};
