<?php

declare(strict_types=1);

/**
 * Removes the buyers the old demo seeders left in a database that was seeded
 * before `db:seed` stopped creating them: CustomerSeeder's factory customers
 * (with their addresses) and OrderSeeder's orders. Sign-ups and the orders a
 * checkout wrote are never touched.
 *
 *   php scripts/purge-seeded-buyers.php            # trial: runs it all, reports, rolls back
 *   php scripts/purge-seeded-buyers.php --delete   # the same run, committed
 *
 * A seeded customer has all of: the customer role only, an address at
 * example.com / .net / .org, and a password hash shared with another account
 * (the factory hashes one password once per run; no sign-up shares a hash).
 * It is kept, and listed, when anything shows it was used: a sign-in, an app
 * token, a session, a cart, a review, or an order that is not a seeded one.
 *
 * A seeded order belongs to a seeded customer or to the seeder's test customer
 * and was written without a checkout: no zone, no checkout totals, never paid,
 * invoiced, refunded, returned, disputed, synced to CSA or given a waybill.
 * Any other order of those accounts is kept and listed.
 *
 * Refused in production, where the demo seeders never ran.
 */

use App\Models\User;
use App\Support\OrderTotalSplit;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$commit = in_array('--delete', $argv, true);
$unknown = array_values(array_diff(array_slice($argv, 1), ['--delete']));

if ($unknown !== []) {
    fwrite(STDERR, 'Opsi tidak dikenal: '.implode(' ', $unknown).PHP_EOL);
    exit(2);
}

if (app()->isProduction()) {
    fwrite(STDERR, 'Ditolak: APP_ENV=production. Seeder demo tidak pernah berjalan di production.'.PHP_EOL);
    exit(1);
}

const TEST_CUSTOMER_EMAIL = 'customer@oceanmall.test';

$connection = DB::connection();
echo 'Database : '.$connection->getDriverName().' · '.$connection->getDatabaseName().' · APP_ENV='.app()->environment().PHP_EOL;
echo 'Mode     : '.($commit ? 'HAPUS (permanen)' : 'PERCOBAAN (semua dibatalkan di akhir)').PHP_EOL.PHP_EOL;

/** Rows of $table whose $column is one of $ids, as a query per 500 ids. */
$each = static function (string $table, string $column, array $ids, callable $do): void {
    foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
        $do(DB::table($table)->whereIn($column, $chunk));
    }
};

$deleted = [];
$delete = static function (string $table, string $column, array $ids, ?callable $scope = null) use (&$deleted, $each): void {
    if ($ids === [] || ! Schema::hasTable($table)) {
        return;
    }

    $each($table, $column, $ids, static function ($query) use (&$deleted, $table, $scope): void {
        if ($scope !== null) {
            $scope($query);
        }

        $deleted[$table] = ($deleted[$table] ?? 0) + $query->delete();
    });
};

/** @return list<int> the distinct values of $column in $table among $ids. */
$having = static function (string $table, string $column, array $ids, ?callable $scope = null) use ($each): array {
    if ($ids === [] || ! Schema::hasTable($table)) {
        return [];
    }

    $found = [];
    $each($table, $column, $ids, static function ($query) use (&$found, $column, $scope): void {
        if ($scope !== null) {
            $scope($query);
        }

        foreach ($query->distinct()->pluck($column) as $value) {
            $found[] = (int) $value;
        }
    });

    return array_values(array_unique($found));
};

$morph = (new User)->getMorphClass();
$customerRole = (string) config('shopper.admin.roles.user');
$rolesTable = (string) config('permission.table_names.roles', 'roles');
$modelRolesTable = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
$modelPermissionsTable = (string) config('permission.table_names.model_has_permissions', 'model_has_permissions');
$morphKey = (string) config('permission.column_names.model_morph_key', 'model_id');

$orders = shopper_table('orders');
$orderItems = shopper_table('order_items');
$orderAddresses = shopper_table('order_addresses');
$orderShipping = shopper_table('order_shipping');

DB::beginTransaction();

try {
    // --- Seeded customers -------------------------------------------------
    $users = DB::table('users')->get(['id', 'email', 'password', 'last_login_at']);

    /** @var Collection<int, list<string>> $rolesOf */
    $rolesOf = DB::table($modelRolesTable.' as m')
        ->join($rolesTable.' as r', 'r.id', '=', 'm.role_id')
        ->where('m.model_type', $morph)
        ->get(['m.'.$morphKey.' as user_id', 'r.name'])
        ->groupBy('user_id')
        ->map(static fn (Collection $rows): array => $rows->pluck('name')->all());

    $sharedHash = $users->countBy('password')->filter(static fn (int $count): bool => $count > 1);

    $seeded = $users
        ->filter(static fn (object $user): bool => $sharedHash->has($user->password)
            && preg_match('/@example\.(com|net|org)$/i', (string) $user->email) === 1
            && ($rolesOf->get($user->id) ?? []) === [$customerRole])
        ->keyBy('id');

    $seededIds = $seeded->keys()->map(static fn ($id): int => (int) $id)->all();
    $testCustomerId = $users->firstWhere('email', TEST_CUSTOMER_EMAIL)?->id;
    $ownerIds = $testCustomerId === null ? $seededIds : [...$seededIds, (int) $testCustomerId];

    // --- Their orders: seeded, or kept -------------------------------------
    $owned = collect();
    $each($orders, 'customer_id', $ownerIds, static function ($query) use (&$owned): void {
        $owned = $owned->concat($query->get(['id', 'number', 'customer_id', 'zone_id', 'paid_at', 'invoice_number', 'metadata', 'shipping_address_id', 'billing_address_id']));
    });
    $ownedIds = $owned->pluck('id')->map(static fn ($id): int => (int) $id)->all();

    // Why an order is not a seeded one, by order id.
    $kept = [];
    $keep = static function (array $ids, string $reason) use (&$kept): void {
        foreach ($ids as $id) {
            $kept[$id] ??= $reason;
        }
    };

    foreach ($owned as $order) {
        $metadata = is_string($order->metadata) ? json_decode($order->metadata, true) : null;

        if ($order->zone_id !== null) {
            $keep([(int) $order->id], 'punya zona (ditulis checkout)');
        } elseif (is_array($metadata) && array_key_exists(OrderTotalSplit::CHECKOUT_TOTALS, $metadata)) {
            $keep([(int) $order->id], 'punya total checkout');
        } elseif ($order->paid_at !== null || $order->invoice_number !== null) {
            $keep([(int) $order->id], 'sudah dibayar atau punya invoice');
        }
    }

    foreach ([
        shopper_table('payment_transactions') => 'punya transaksi pembayaran',
        'order_payment_proofs' => 'punya bukti transfer',
        shopper_table('order_refunds') => 'punya refund',
        'order_return_requests' => 'punya pengajuan retur',
        'payment_disputes' => 'punya sengketa pembayaran',
        'discount_redemptions' => 'memakai kupon',
        'csa_sync_records' => 'sudah dikirim ke CSA',
    ] as $table => $reason) {
        $keep($having($table, 'order_id', $ownedIds), $reason);
    }

    $keep($having('order_shipments', 'order_id', $ownedIds, static fn ($query) => $query->where(
        static fn ($q) => $q->whereNotNull('awb')->orWhereNotNull('tracking_number')->orWhereNotNull('external_reference'),
    )), 'paketnya punya resi');
    $keep($having($orderShipping, 'order_id', $ownedIds, static fn ($query) => $query->where(
        static fn ($q) => $q->whereNotNull('tracking_number')->orWhereNotNull('shipped_at'),
    )), 'paketnya punya resi');

    $seededOrders = $owned->reject(static fn (object $order): bool => isset($kept[(int) $order->id]));
    $seededOrderIds = $seededOrders->pluck('id')->map(static fn ($id): int => (int) $id)->all();

    // --- Seeded customers that show use are kept ---------------------------
    $used = [];
    $use = static function (array $ids, string $reason) use (&$used): void {
        foreach ($ids as $id) {
            $used[$id] ??= $reason;
        }
    };

    $use($owned->filter(static fn (object $order): bool => isset($kept[(int) $order->id]))
        ->pluck('customer_id')->map(static fn ($id): int => (int) $id)->intersect($seededIds)->all(), 'punya pesanan yang dipertahankan');
    $use($seeded->filter(static fn (object $user): bool => $user->last_login_at !== null)->keys()->all(), 'pernah masuk');
    $use($having('personal_access_tokens', 'tokenable_id', $seededIds, static fn ($query) => $query->where('tokenable_type', $morph)), 'punya token aplikasi');
    $use($having('sessions', 'user_id', $seededIds), 'punya sesi web');
    $use($having(shopper_table('carts'), 'customer_id', $seededIds), 'punya keranjang');
    $use($having(shopper_table('reviews'), 'author_id', $seededIds, static fn ($query) => $query->where('author_type', $morph)), 'menulis ulasan');
    $use($having('review_reports', 'user_id', $seededIds), 'melaporkan ulasan');

    $purgeIds = array_values(array_diff($seededIds, array_keys($used)));
    $purgeEmails = $seeded->only($purgeIds)->pluck('email')->all();

    // An order goes only with its owner, or when it is the test customer's.
    $purgeOrders = $seededOrders->filter(static fn (object $order): bool => in_array((int) $order->customer_id, $purgeIds, true)
        || ($testCustomerId !== null && (int) $order->customer_id === (int) $testCustomerId));
    $purgeOrderIds = $purgeOrders->pluck('id')->map(static fn ($id): int => (int) $id)->all();

    // --- Delete: the orders -------------------------------------------------
    $shipmentIds = $purgeOrderIds === [] || ! Schema::hasTable('order_shipments') ? [] : collect(array_chunk($purgeOrderIds, 500))
        ->flatMap(static fn (array $chunk) => DB::table('order_shipments')->whereIn('order_id', $chunk)->pluck('id'))->all();
    $shippingIds = $purgeOrderIds === [] ? [] : collect(array_chunk($purgeOrderIds, 500))
        ->flatMap(static fn (array $chunk) => DB::table($orderShipping)->whereIn('order_id', $chunk)->pluck('id'))->all();

    $delete('order_shipment_lines', 'order_shipment_id', $shipmentIds);
    $delete('order_shipments', 'order_id', $purgeOrderIds);
    $delete(shopper_table('order_shipping_events'), 'order_shipping_id', $shippingIds);
    $delete($orderItems, 'order_id', $purgeOrderIds);
    $delete($orderShipping, 'order_id', $purgeOrderIds);
    $delete('order_notes', 'order_id', $purgeOrderIds);
    $delete('allocation_override_logs', 'order_id', $purgeOrderIds);

    // In-app notifications about those orders (data is TEXT: matched in PHP).
    if ($purgeOrderIds !== [] && Schema::hasTable('notifications')) {
        $about = array_flip($purgeOrderIds);
        $stale = DB::table('notifications')->where('notifiable_type', $morph)->get(['id', 'data'])
            ->filter(static function (object $row) use ($about): bool {
                $orderId = json_decode((string) $row->data, true)['order_id'] ?? null;

                return is_numeric($orderId) && isset($about[(int) $orderId]);
            })->pluck('id')->all();
        $delete('notifications', 'id', $stale);
    }

    $addressIds = $purgeOrders->flatMap(static fn (object $order): array => [$order->shipping_address_id, $order->billing_address_id])
        ->filter()->map(static fn ($id): int => (int) $id)->unique()->values()->all();

    $delete($orders, 'id', $purgeOrderIds);

    // --- Delete: the customers ----------------------------------------------
    $delete(shopper_table('user_addresses'), 'user_id', $purgeIds);
    $delete(shopper_table('users_geolocation_history'), 'user_id', $purgeIds);
    $delete($modelRolesTable, $morphKey, $purgeIds, static fn ($query) => $query->where('model_type', $morph));
    $delete($modelPermissionsTable, $morphKey, $purgeIds, static fn ($query) => $query->where('model_type', $morph));
    $delete('notifications', 'notifiable_id', $purgeIds, static fn ($query) => $query->where('notifiable_type', $morph));
    $delete('password_reset_tokens', 'email', $purgeEmails);

    // Order addresses of the deleted orders and customers that no order uses.
    $addressIds = array_values(array_unique([
        ...$addressIds,
        ...($purgeIds === [] ? [] : collect(array_chunk($purgeIds, 500))
            ->flatMap(static fn (array $chunk) => DB::table($orderAddresses)->whereIn('customer_id', $chunk)->pluck('id'))
            ->map(static fn ($id): int => (int) $id)->all()),
    ]));
    $inUse = array_merge($having($orders, 'shipping_address_id', $addressIds), $having($orders, 'billing_address_id', $addressIds));
    $delete($orderAddresses, 'id', array_values(array_diff($addressIds, $inUse)));

    $delete('users', 'id', $purgeIds);

    // --- Report ---------------------------------------------------------------
    $customersLeft = DB::table($modelRolesTable.' as m')
        ->join($rolesTable.' as r', 'r.id', '=', 'm.role_id')
        ->where('m.model_type', $morph)->where('r.name', $customerRole)->count();

    echo 'Akun pembeli dari seeder   : '.count($seededIds).' ditemukan, '.count($purgeIds).' dihapus, '.count($used).' dipertahankan'.PHP_EOL;
    echo 'Pesanan dari seeder        : '.count($seededOrderIds).' ditemukan, '.count($purgeOrderIds).' dihapus'.PHP_EOL;
    echo 'Pesanan lain milik akun itu: '.count($kept).' dipertahankan'.PHP_EOL;
    echo 'Akun uji '.TEST_CUSTOMER_EMAIL.': '.($testCustomerId === null ? 'tidak ada' : 'dipertahankan').PHP_EOL;
    echo 'Tersisa sesudahnya         : '.$customersLeft.' akun pembeli, '.DB::table($orders)->count().' pesanan'.PHP_EOL;

    if ($used !== []) {
        echo PHP_EOL.'Akun seeder yang dipertahankan:'.PHP_EOL;
        foreach (array_slice($used, 0, 30, true) as $id => $reason) {
            echo '  #'.$id.' '.$seeded->get($id)->email.': '.$reason.PHP_EOL;
        }
    }

    if ($kept !== []) {
        echo PHP_EOL.'Pesanan yang dipertahankan:'.PHP_EOL;
        foreach (array_slice($kept, 0, 30, true) as $id => $reason) {
            echo '  '.$owned->firstWhere('id', $id)->number.': '.$reason.PHP_EOL;
        }
    }

    echo PHP_EOL.'Baris terhapus per tabel:'.PHP_EOL;
    foreach (array_filter($deleted) ?: ['(tidak ada)' => ''] as $table => $rows) {
        echo '  '.str_pad((string) $table, 34).$rows.PHP_EOL;
    }

    if ($commit) {
        DB::commit();
        echo PHP_EOL.'SELESAI: perubahan disimpan.'.PHP_EOL;
    } else {
        DB::rollBack();
        echo PHP_EOL.'PERCOBAAN: semua dibatalkan, tidak ada yang berubah. Ulangi dengan --delete untuk benar-benar menghapus.'.PHP_EOL;
    }
} catch (Throwable $e) {
    DB::rollBack();
    fwrite(STDERR, PHP_EOL.'GAGAL, semua dibatalkan: '.$e->getMessage().PHP_EOL);
    exit(1);
}
