<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('order_return_requests') || Schema::hasColumn('order_return_requests', 'evidence_disk')) {
            return;
        }

        Schema::table('order_return_requests', static function (Blueprint $table): void {
            $table->string('evidence_disk', 32)->nullable()->after('evidence_paths');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('order_return_requests') || ! Schema::hasColumn('order_return_requests', 'evidence_disk')) {
            return;
        }

        Schema::table('order_return_requests', static function (Blueprint $table): void {
            $table->dropColumn('evidence_disk');
        });
    }
};
