<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each card payment confirmed before its order existed became
 * (App\Models\ConfirmFirstOutcome). order_id has no foreign key: the row
 * keeps saying the payment was used even if its order is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('confirm_first_outcomes', static function (Blueprint $table): void {
            $table->id();
            $table->string('driver', 64);
            $table->string('reference');
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();
            $table->unique(['driver', 'reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('confirm_first_outcomes');
    }
};
