<?php

declare(strict_types=1);

namespace App\Actions\Orders;

use App\Support\StoreSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Shopper\Core\Models\Order;

/**
 * Generates an atomic, collision-safe monthly sequential invoice number
 * (format: `{PREFIX}-{YYYYMM}-{00001}`) using `invoice_sequences`.
 */
final class GenerateInvoiceNumber
{
    public function handle(Order $order): string
    {
        if (is_string($order->invoice_number) && trim($order->invoice_number) !== '') {
            return trim($order->invoice_number);
        }

        $prefix = 'INV';

        try {
            $configured = resolve(StoreSettings::class)->get('invoice_prefix', ttl: 300);
            if (is_string($configured) && trim($configured) !== '') {
                $prefix = strtoupper((string) preg_replace('/[^A-Za-z0-9\-]/', '', trim($configured))) ?: 'INV';
            }
        } catch (\Throwable) {
            // Fall back to default prefix before settings exist.
        }

        $rawDate = $order->paid_at ?? $order->created_at;
        $periodKey = ($rawDate !== null ? Carbon::parse($rawDate) : now())->format('Ym');

        $next = DB::transaction(static function () use ($periodKey): int {
            $now = now()->format('Y-m-d H:i:s');
            $driver = DB::getDriverName();

            // Atomic single-statement upsert avoids both first-of-month PK collisions
            // and MySQL InnoDB's INSERT IGNORE (S-lock) -> SELECT FOR UPDATE (X-lock)
            // lock-upgrade deadlock (SQLSTATE 40001 / error 1213).
            if ($driver === 'pgsql') {
                $row = DB::selectOne(
                    'INSERT INTO invoice_sequences (period_key, last_number, created_at, updated_at) '
                    .'VALUES (?, 1, ?, ?) '
                    .'ON CONFLICT (period_key) DO UPDATE '
                    .'SET last_number = invoice_sequences.last_number + 1, updated_at = EXCLUDED.updated_at '
                    .'RETURNING last_number',
                    [$periodKey, $now, $now],
                );

                return (int) ($row->last_number ?? 1);
            }

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::statement(
                    'INSERT INTO invoice_sequences (period_key, last_number, created_at, updated_at) '
                    .'VALUES (?, LAST_INSERT_ID(1), ?, ?) '
                    .'ON DUPLICATE KEY UPDATE last_number = LAST_INSERT_ID(last_number + 1), updated_at = VALUES(updated_at)',
                    [$periodKey, $now, $now],
                );

                $row = DB::selectOne('SELECT LAST_INSERT_ID() AS last_number');

                return (int) ($row->last_number ?? 1);
            }

            // SQLite (single writer): upsert + read back inside the transaction.
            DB::table('invoice_sequences')->insertOrIgnore([
                'period_key' => $periodKey,
                'last_number' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $row = DB::table('invoice_sequences')
                ->where('period_key', $periodKey)
                ->first();

            $number = (int) ($row?->last_number ?? 0) + 1;
            DB::table('invoice_sequences')
                ->where('period_key', $periodKey)
                ->update([
                    'last_number' => $number,
                    'updated_at' => $now,
                ]);

            return $number;
        }, 5);

        return sprintf('%s-%s-%05d', $prefix, $periodKey, $next);
    }
}
