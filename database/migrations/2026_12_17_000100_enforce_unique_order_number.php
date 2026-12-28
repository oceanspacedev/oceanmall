<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Makes sh_orders.number unique. Checkouts that ran at the same time took the
 * same number (generate_number() counted from the newest order it could read).
 * Of each shared number the order that already owns its CSA sale sync record
 * keeps it (otherwise the lowest id keeps it); every other order becomes
 * "{number}-{id}" and records its original number in sh_orders.renumbered_from
 * (a dedicated column independent of mutable metadata JSON).
 *
 * down() puts the plain index back and leaves the renumbered numbers and
 * renumbered_from values intact so payment/booking identity is never lost.
 */
return new class extends Migration
{
    /** The length of sh_orders.number (Shopper's create_orders_table). */
    private const int NUMBER_LENGTH = 32;

    public function up(): void
    {
        $orders = shopper_table('orders');

        if (! Schema::hasColumn($orders, 'renumbered_from')) {
            Schema::table($orders, static function (Blueprint $table): void {
                $table->string('renumbered_from', self::NUMBER_LENGTH)->nullable()->after('number')->index();
            });
        }

        $this->renumberDuplicates($orders);

        if (! Schema::hasIndex($orders, $this->uniqueIndex())) {
            Schema::table($orders, function (Blueprint $table): void {
                $table->unique('number', $this->uniqueIndex());
            });
        }

        if (Schema::hasIndex($orders, 'idx_orders_number')) {
            Schema::table($orders, static function (Blueprint $table): void {
                $table->dropIndex('idx_orders_number');
            });
        }
    }

    public function down(): void
    {
        $orders = shopper_table('orders');

        if (! Schema::hasIndex($orders, 'idx_orders_number')) {
            Schema::table($orders, static function (Blueprint $table): void {
                $table->index('number', 'idx_orders_number');
            });
        }

        if (Schema::hasIndex($orders, $this->uniqueIndex())) {
            Schema::table($orders, function (Blueprint $table): void {
                $table->dropUnique($this->uniqueIndex());
            });
        }
    }

    private function uniqueIndex(): string
    {
        return shopper_table('orders').'_number_unique';
    }

    private function renumberDuplicates(string $orders): void
    {
        $shared = DB::table($orders)
            ->select('number')
            ->groupBy('number')
            ->havingRaw('count(*) > 1')
            ->pluck('number');

        foreach ($shared as $number) {
            $this->renumberGroup($orders, $number);
        }
    }

    /**
     * Locks every duplicate row sharing $number in ascending id order inside
     * one transaction before resolving CSA ownership and renumbering, so
     * SyncOrderToCsa (which also locks the order row before firstOrCreate)
     * cannot claim pos_reference between ownerIdToKeep() and the update.
     * Writes only `number` and the dedicated `renumbered_from` column so
     * concurrent metadata JSON writes never clobber or get clobbered.
     */
    private function renumberGroup(string $orders, string $number): void
    {
        DB::transaction(function () use ($orders, $number): void {
            $rows = DB::table($orders)
                ->where('number', $number)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'number']);

            if ($rows->count() <= 1) {
                return;
            }

            $ids = $rows->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
            $keepId = $this->ownerIdToKeep($ids, $number);

            foreach ($rows as $row) {
                $id = (int) $row->id;
                if ($id === $keepId) {
                    continue;
                }

                $original = (string) $row->number;

                DB::table($orders)->where('id', $id)->update([
                    'number' => $this->freeNumber($orders, $original, $id),
                    'renumbered_from' => $original,
                ]);
            }
        });
    }

    /**
     * Preserves CSA ERP external reference ownership: if one duplicate order
     * already owns csa_sync_records.pos_reference for this number, it keeps
     * the number so retries and cancellations stay bound to its CSA sale and
     * the other duplicate gets a free number; otherwise the lowest id keeps it.
     *
     * @param  list<int>  $ids
     */
    private function ownerIdToKeep(array $ids, string $number): int
    {
        if (Schema::hasTable('csa_sync_records')) {
            $owner = DB::table('csa_sync_records')
                ->whereIn('order_id', $ids)
                ->where('document_kind', 'sale')
                ->where('pos_reference', $number)
                ->orderBy('id')
                ->value('order_id');

            if ($owner !== null) {
                return (int) $owner;
            }
        }

        return $ids[0];
    }

    /**
     * "{number}-{id}", or "{number}-{id}-2" and on when that is taken, the
     * number shortened as far as the suffix needs to fit the column.
     */
    private function freeNumber(string $orders, string $number, int $id): string
    {
        for ($attempt = 1; ; $attempt++) {
            $suffix = '-'.$id.($attempt > 1 ? '-'.$attempt : '');
            $candidate = mb_substr($number, 0, self::NUMBER_LENGTH - mb_strlen($suffix)).$suffix;

            if (! DB::table($orders)->where('number', $candidate)->exists()) {
                return $candidate;
            }
        }
    }
};
