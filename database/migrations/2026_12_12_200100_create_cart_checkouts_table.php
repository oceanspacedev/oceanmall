<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where each cart's order ships and the delivery picked for it
 * (App\Models\CartCheckout), kept out of the web session and the app's
 * cache. Expand-only: the previous release never reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cart_checkouts', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cart_id')->unique()->constrained(shopper_table('carts'))->cascadeOnDelete();
            $table->unsignedInteger('revision')->default(0);
            $table->json('shipping_address')->nullable();
            $table->json('shipping_option')->nullable();
            $table->json('shipping_options_by_shipment')->nullable();
            $table->json('allocation_plan')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_checkouts');
    }
};
