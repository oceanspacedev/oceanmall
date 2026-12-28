<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Gives every order a random code (sh_orders.public_id, a UUID v4) for its
 * storefront links, so a link no longer counts orders. A string column, not a
 * native uuid: PostgreSQL errors on a malformed uuid literal. New orders get
 * theirs from the creating listener in AppServiceProvider.
 *
 * Re-runnable after an interruption: the column and the index are added only
 * when missing, and only rows still without a code are written.
 */
return new class extends Migration
{
    public function up(): void
    {
        $orders = shopper_table('orders');

        if (! Schema::hasColumn($orders, 'public_id')) {
            Schema::table($orders, static function (Blueprint $table): void {
                $table->string('public_id', 36)->nullable()->after('number');
            });
        }

        // Soft-deleted rows too; no model events and updated_at stays.
        DB::table($orders)
            ->whereNull('public_id')
            ->select('id')
            ->chunkById(500, static function ($rows) use ($orders): void {
                DB::transaction(static function () use ($rows, $orders): void {
                    foreach ($rows as $row) {
                        DB::table($orders)
                            ->where('id', $row->id)
                            ->whereNull('public_id')
                            ->update(['public_id' => (string) Str::uuid()]);
                    }
                });
            });

        if (! Schema::hasIndex($orders, $this->uniqueIndex())) {
            Schema::table($orders, function (Blueprint $table): void {
                $table->unique('public_id', $this->uniqueIndex());
            });
        }
    }

    public function down(): void
    {
        $orders = shopper_table('orders');

        if (Schema::hasIndex($orders, $this->uniqueIndex())) {
            Schema::table($orders, function (Blueprint $table): void {
                $table->dropUnique($this->uniqueIndex());
            });
        }

        if (Schema::hasColumn($orders, 'public_id')) {
            Schema::table($orders, static function (Blueprint $table): void {
                $table->dropColumn('public_id');
            });
        }
    }

    private function uniqueIndex(): string
    {
        return shopper_table('orders').'_public_id_unique';
    }
};
