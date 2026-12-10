<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('csa_sync_records')) {
            return;
        }

        Schema::create('csa_sync_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->string('api_type', 20)->default('bjual_x'); // bjual_x | bso_x
            $table->string('document_kind', 20)->default('sale'); // sale | return
            $table->string('pos_reference', 80)->unique(); // ctrxnum_pos / ccustpo
            $table->string('status', 30)->default('pending')->index(); // pending | processing | synced | cancel_pending | cancelled | failed | cancel_failed
            $table->unsignedInteger('attempts')->default(0);

            // Identifiers returned by CSA on action:add (required for action:cancel)
            $table->string('csa_site_id', 60)->nullable();
            $table->string('csa_customer_id', 80)->nullable();
            $table->string('csa_customer_name', 160)->nullable();
            $table->string('csa_warehouse_id', 80)->nullable();
            $table->string('csa_document_number', 100)->nullable()->index(); // cconum or csonum

            $table->string('last_action', 20)->nullable(); // add | cancel
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->text('last_error')->nullable();
            $table->json('request_payload')->nullable();
            $table->json('response_payload')->nullable();

            $table->timestamp('synced_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('last_attempted_at')->nullable();
            $table->timestamps();

            $table->unique(['order_id', 'document_kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('csa_sync_records');
    }
};
