<?php

declare(strict_types=1);

/**
 * Lane L5 (security) fixtures: the people and records the authorization probes
 * in e2e/readiness/l5 need. Every run makes fresh accounts (unique e-mails), so
 * per-account rate limits never carry over from an earlier run.
 *
 *   php scripts/qa/l5-fixtures.php            prints one JSON object
 *
 * It writes only to this checkout's own database and `local` disk. It makes no
 * provider call: orders are inserted directly, not checked out.
 */

use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Shopper\Core\Models\Order;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$run = now()->format('His').Str::lower(Str::random(4));
$password = 'password123';

// A fixed base32 secret: the specs compute the matching one-time codes.
$totpSecret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

$person = static function (string $key, string $role, bool $verified = true, array $extra = []) use ($run, $password): User {
    $user = User::query()->create([
        'first_name' => 'L5'.ucfirst($key),
        'last_name' => 'Run'.$run,
        'email' => "l5-{$key}-{$run}@example.com",
        'password' => Hash::make($password),
        'email_verified_at' => $verified ? now() : null,
        ...$extra,
    ]);
    $user->assignRole($role);

    return $user;
};

$a = $person('a', 'user');
$b = $person('b', 'user');
$unverified = $person('unverified', 'user', verified: false);
$manager = $person('manager', 'manager');
// An administrator the staff spec demotes mid-session.
$staffDemoted = $person('staffdemote', 'administrator');
$staff2fa = $person('staff2fa', 'administrator', extra: [
    'store_two_factor_secret' => encrypt($totpSecret),
]);
$customer2fa = $person('customer2fa', 'user', extra: [
    'two_factor_secret' => Fortify::currentEncrypter()->encrypt($totpSecret),
    'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['l5-recovery-'.$run.'-one', 'l5-recovery-'.$run.'-two'])),
    'two_factor_confirmed_at' => now(),
]);

$template = Order::query()->whereHas('items')->latest('id')->firstOrFail();
$inventoryId = (int) DB::table('sh_inventories')->value('id');
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

$orderFor = static function (User $customer, string $suffix) use ($template, $run, $inventoryId, $png): array {
    $now = now();

    $addressId = DB::table('sh_order_addresses')->insertGetId([
        'customer_id' => $customer->id,
        'first_name' => $customer->first_name,
        'last_name' => $customer->last_name,
        'street_address' => 'Jl. Rahasia '.$suffix.' No. 7',
        'postal_code' => '45111',
        'city' => 'Cirebon',
        'phone' => '0812000'.random_int(10000, 99999),
        'country_name' => 'Indonesia',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $orderId = DB::table('sh_orders')->insertGetId([
        'number' => 'ORD-L5-'.$run.'-'.$suffix,
        'price_amount' => $template->price_amount,
        'status' => 'new',
        'payment_status' => 'pending',
        'shipping_status' => 'unfulfilled',
        'currency_code' => $template->currency_code,
        'payment_method_id' => DB::table('sh_payment_methods')->where('slug', 'bank-transfer')->value('id'),
        'channel_id' => $template->channel_id,
        'zone_id' => $template->zone_id,
        'customer_id' => $customer->id,
        'shipping_address_id' => $addressId,
        'billing_address_id' => $addressId,
        'notes' => 'Catatan pelanggan '.$suffix,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $itemIds = [];
    foreach ($template->items as $item) {
        $itemIds[] = DB::table('sh_order_items')->insertGetId([
            'order_id' => $orderId,
            'name' => $item->name,
            'sku' => $item->sku,
            'product_type' => $item->product_type,
            'product_id' => $item->product_id,
            'quantity' => $item->quantity,
            'unit_price_amount' => $item->unit_price_amount,
            'unit_cost_amount' => 111111,
            'fulfillment_status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    $shipmentId = DB::table('order_shipments')->insertGetId([
        'order_id' => $orderId,
        'inventory_id' => $inventoryId,
        'carrier_code' => 'jne',
        'carrier_name' => 'JNE',
        'status' => 'shipped',
        'awb' => 'L5AWB'.$run.$suffix,
        'tracking_number' => 'L5AWB'.$run.$suffix,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $proofPath = 'payment-proofs/'.$orderId.'/l5-'.$run.'.png';
    Storage::disk('local')->put($proofPath, $png);
    $proofId = DB::table('order_payment_proofs')->insertGetId([
        'order_id' => $orderId,
        'user_id' => $customer->id,
        'disk' => 'local',
        'path' => $proofPath,
        'original_name' => 'bukti-'.$suffix.'.png',
        'mime_type' => 'image/png',
        'size' => strlen($png),
        'status' => 'pending',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $evidencePath = 'return-evidence/'.$orderId.'/l5-'.$run.'.png';
    Storage::disk('local')->put($evidencePath, $png);
    $returnId = DB::table('order_return_requests')->insertGetId([
        'order_id' => $orderId,
        'user_id' => $customer->id,
        'status' => 'requested',
        'reason' => 'damaged',
        'items' => json_encode([['order_item_id' => $itemIds[0], 'qty' => 1]]),
        'evidence_paths' => json_encode([$evidencePath]),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    // Staff-only note: no customer surface may show it.
    DB::table('order_notes')->insert([
        'order_id' => $orderId,
        'type' => 'internal',
        'body' => 'L5-INTERNAL-NOTE-'.$suffix.'-'.$run,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $notificationId = (string) Str::uuid();
    DB::table('notifications')->insert([
        'id' => $notificationId,
        'type' => 'App\\Notifications\\OrderStatusNotification',
        'notifiable_type' => $customer->getMorphClass(),
        'notifiable_id' => $customer->id,
        'data' => json_encode(['title' => 'L5 '.$suffix, 'body' => 'Pesanan diperbarui', 'order_number' => 'ORD-L5-'.$run.'-'.$suffix]),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $savedAddressId = DB::table('sh_user_addresses')->insertGetId([
        'user_id' => $customer->id,
        'first_name' => $customer->first_name,
        'last_name' => $customer->last_name,
        'street_address' => 'Jl. Alamat Tersimpan '.$suffix,
        'postal_code' => '45111',
        'city' => 'Cirebon',
        'phone_number' => '081200000000',
        'type' => 'shipping',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    // Pending provider payments the webhook probes name: Komerce never issued them.
    foreach (['komerce' => 'L5PAY-', 'qrisly' => 'L5QR-'] as $driver => $prefix) {
        DB::table('sh_payment_transactions')->insert([
            'order_id' => $orderId,
            'driver' => $driver,
            'type' => 'authorize',
            'status' => 'pending',
            'amount' => (int) $template->price_amount,
            'currency_code' => $template->currency_code,
            'reference' => $prefix.$run.'-'.$suffix,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    return [
        'payment_reference' => 'L5PAY-'.$run.'-'.$suffix,
        'qris_reference' => 'L5QR-'.$run.'-'.$suffix,
        'id' => $orderId,
        'number' => 'ORD-L5-'.$run.'-'.$suffix,
        'item_ids' => $itemIds,
        'shipment_id' => $shipmentId,
        'proof_id' => $proofId,
        'proof_path' => $proofPath,
        'return_id' => $returnId,
        'evidence_path' => $evidencePath,
        'notification_id' => $notificationId,
        'saved_address_id' => $savedAddressId,
    ];
};

$orderA = $orderFor($a, 'A');
$orderB = $orderFor($b, 'B');

$variant = ProductVariant::query()
    ->whereHas('product', static fn ($q) => $q->scopes('publish'))
    ->get()
    ->first(static fn (ProductVariant $v): bool => (int) $v->stock > 5);
$product = $variant->product;
$reviewId = DB::table('sh_reviews')->insertGetId([
    'rating' => 5,
    'title' => 'L5 review',
    'content' => 'L5 review body',
    'approved' => true,
    'reviewrateable_type' => $product->getMorphClass(),
    'reviewrateable_id' => $product->id,
    'author_type' => $a->getMorphClass(),
    'author_id' => $a->id,
    'created_at' => now(),
    'updated_at' => now(),
]);

$token = static fn (User $user): string => $user->createToken('mobile')->plainTextToken;

echo json_encode([
    'run' => $run,
    'password' => $password,
    'totp_secret' => $totpSecret,
    'recovery_code' => 'l5-recovery-'.$run.'-one',
    'admin' => ['email' => 'admin@oceanmall.test'],
    'a' => ['id' => $a->id, 'email' => $a->email, 'token' => $token($a), 'order' => $orderA],
    'b' => ['id' => $b->id, 'email' => $b->email, 'token' => $token($b), 'order' => $orderB],
    'unverified' => ['id' => $unverified->id, 'email' => $unverified->email, 'token' => $token($unverified)],
    'manager' => ['id' => $manager->id, 'email' => $manager->email],
    'staff2fa' => ['id' => $staff2fa->id, 'email' => $staff2fa->email],
    'staffdemote' => ['id' => $staffDemoted->id, 'email' => $staffDemoted->email],
    'customer2fa' => ['id' => $customer2fa->id, 'email' => $customer2fa->email],
    'product' => ['id' => $product->id, 'slug' => $product->slug, 'variant_id' => $variant->id],
    'review_id' => $reviewId,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
