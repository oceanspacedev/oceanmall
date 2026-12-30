<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SKUs sold as a bundle and what each consists of (App\Models\BundleComponent),
 * what an order line was made of when it was sold (bundle_contents), and
 * which stock movements were made by selling one. Expand-only: the previous
 * release reads none of it, and no SKU is a bundle until staff link it.
 *
 * No foreign keys: a SKU deleted on one side must neither delete nor detach
 * the stock movements of the other.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bundle_components', static function (Blueprint $table): void {
            $table->id();
            $table->string('bundle_type', 50);
            $table->unsignedBigInteger('bundle_id');
            $table->string('component_type', 50);
            $table->unsignedBigInteger('component_id');
            $table->unsignedInteger('quantity');
            $table->timestamps();

            $table->unique(['bundle_type', 'bundle_id', 'component_type', 'component_id'], 'bundle_components_unique');
            $table->index(['component_type', 'component_id'], 'bundle_components_component');
        });

        Schema::table(shopper_table('inventory_histories'), static function (Blueprint $table): void {
            $table->integer('bundle_units')->nullable();
            $table->string('bundle_type', 50)->nullable();
            $table->unsignedBigInteger('bundle_id')->nullable();
        });

        Schema::table(shopper_table('order_items'), static function (Blueprint $table): void {
            $table->json('bundle_contents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table(shopper_table('order_items'), static function (Blueprint $table): void {
            $table->dropColumn('bundle_contents');
        });

        Schema::table(shopper_table('inventory_histories'), static function (Blueprint $table): void {
            $table->dropColumn(['bundle_units', 'bundle_type', 'bundle_id']);
        });

        Schema::dropIfExists('bundle_components');
    }
};
