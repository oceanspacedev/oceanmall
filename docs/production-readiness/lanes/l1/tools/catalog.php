<?php

declare(strict_types=1);

/*
 | Lane L1: the Komerce Payment catalogue (GET /api/v1/user/methods, sandbox) next to the
 | store's enabled Komerce payment methods. Prints codes and names only.
 |
 |   php docs/production-readiness/lanes/l1/tools/catalog.php
 */

use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 5);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$response = resolve(App\Integrations\Komerce\Services\PaymentClient::class)->listMethods();
echo "catalogue (GET /api/v1/user/methods):\n";
foreach ((array) data_get($response, 'data', []) as $row) {
    if (is_array($row)) {
        echo sprintf("  %-5s %-10s %-28s min=%s max=%s\n", (string) ($row['payment_type'] ?? '-'), (string) ($row['bank_code'] ?? '-'), (string) ($row['display_name'] ?? '-'), json_encode($row['min_amount'] ?? null), json_encode($row['max_amount'] ?? null));
    }
}

echo "store (sh_payment_methods, driver=komerce):\n";
foreach (DB::table('sh_payment_methods')->where('driver', 'komerce')->orderBy('id')->get() as $method) {
    $meta = json_decode((string) $method->metadata, true) ?: [];
    echo sprintf("  %-22s enabled=%d channel=%-8s type=%s\n", $method->slug, (int) $method->is_enabled, (string) ($meta['channel_code'] ?? '-'), (string) ($meta['payment_type'] ?? '-'));
}
