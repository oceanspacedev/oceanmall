<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which stock movements were made by selling a bundle (App\Stock\StockMovements):
 * the bundle's own row carries bundle_units, each component's row bundle_units
 * and the bundle it moved for. Expand-only, one table (see 000100).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table(shopper_table('inventory_histories'), static function (Blueprint $table): void {
            $table->integer('bundle_units')->nullable();
            $table->string('bundle_type', 50)->nullable();
            $table->unsignedBigInteger('bundle_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table(shopper_table('inventory_histories'), static function (Blueprint $table): void {
            $table->dropColumn(['bundle_units', 'bundle_type', 'bundle_id']);
        });
    }
};
