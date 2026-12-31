<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SKUs sold as a bundle and what each consists of (App\Models\BundleComponent).
 * The bundle migrations change one table each (this one, the stock history
 * 000200, the order items 000300): an order takes those tables in its own
 * order, and one migration altering two of them deadlocked with it on
 * PostgreSQL. Each runs on its own and can be run again.
 *
 * Expand-only: the previous release reads none of it, and no SKU is a bundle
 * until staff link it. Link the first bundle only once every worker of every
 * copy (HTTP, queue, scheduler) runs this release: a worker of the previous
 * one cancels a bundle order onto the bundle SKU's own stock and takes no
 * component for a backorder bundle (docs/deployment.md, "Bundle").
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
    }

    public function down(): void
    {
        Schema::dropIfExists('bundle_components');
    }
};
