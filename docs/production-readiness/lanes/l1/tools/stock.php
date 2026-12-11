<?php

declare(strict_types=1);

/*
 | Lane L1: current stock of products / variants by SKU, plus a coupon's use count.
 |
 |   php docs/production-readiness/lanes/l1/tools/stock.php SKU [SKU...] [--coupon=OCEAN10]
 */

use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 5);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$out = ['stock' => [], 'coupon' => null];

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--coupon=')) {
        $code = substr($arg, 9);
        $out['coupon'] = (array) DB::table('sh_discounts')->where('code', $code)->first(['code', 'total_use', 'usage_limit']);

        continue;
    }

    $variant = DB::table('sh_product_variants')->where('sku', $arg)->value('id');
    [$type, $id] = $variant !== null
        ? ['variant', $variant]
        : ['product', DB::table('sh_products')->where('sku', $arg)->value('id')];

    $out['stock'][$arg] = $id === null ? null : (int) DB::table('sh_inventory_histories')
        ->where('stockable_type', $type)
        ->where('stockable_id', $id)
        ->sum('quantity');
}

echo json_encode($out, JSON_PRETTY_PRINT).PHP_EOL;
