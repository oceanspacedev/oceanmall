<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an order line was made of when it was sold (App\Stock\BundleContents).
 * Expand-only, one table (see 000100).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table(shopper_table('order_items'), static function (Blueprint $table): void {
            $table->json('bundle_contents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table(shopper_table('order_items'), static function (Blueprint $table): void {
            $table->dropColumn('bundle_contents');
        });
    }
};
