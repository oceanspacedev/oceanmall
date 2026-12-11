<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Additive and nullable. Callers store Laravel ciphertext from encrypt(),
        // not an encrypted cast, and User hides both columns. A value already
        // in store_two_factor_secret is treated as confirmed: these columns
        // cannot tell a legacy unconfirmed attempt from a proved factor.
        // Do not clear those rows here.
        Schema::table('users', static function (Blueprint $table): void {
            $table->text('store_two_factor_pending_secret')->nullable();
            $table->text('store_two_factor_pending_recovery_codes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', static function (Blueprint $table): void {
            $table->dropColumn([
                'store_two_factor_pending_secret',
                'store_two_factor_pending_recovery_codes',
            ]);
        });
    }
};
