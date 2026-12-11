<?php

declare(strict_types=1);

/**
 * Data the final verification specs need on the integration candidate (:8180).
 *
 *   php e2e/readiness/integration/fixtures.php <operation> [args...]
 *
 * Prints one JSON value. Refuses to run outside the local candidate database.
 */

use App\Models\AllocationOverrideLog;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\TaxZone;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! app()->isLocal() || DB::connection()->getDatabaseName() !== 'oceanmall_candidate') {
    throw new RuntimeException('Run against the local integration candidate database only.');
}

function customer(): array
{
    $user = User::factory()->create([
        'email' => 'fv-'.Str::lower(Str::random(12)).'@example.com',
        'email_verified_at' => now(),
    ]);

    return ['id' => $user->id, 'email' => $user->email, 'token' => $user->createToken('final-verification')->plainTextToken];
}

function product(int $amount = 200000, int $stock = 20): array
{
    $product = Product::factory()->standard()->create([
        'name' => 'Final Verification '.Str::random(8),
        'is_visible' => true,
        'published_at' => now()->subDay(),
        'weight_value' => 500,
        'weight_unit' => 'g',
        'allow_backorder' => false,
        'security_stock' => 0,
    ]);
    $inventory = Inventory::query()->where('is_default', true)->firstOrFail();
    $product->mutateStock($inventory->id, $stock);
    $product->prices()->create([
        'currency_id' => Currency::query()->where('code', 'IDR')->value('id'),
        'amount' => $amount,
    ]);

    return ['id' => $product->id, 'name' => $product->name, 'slug' => $product->slug, 'inventory' => $inventory->id];
}

/** A throwaway administrator holding only a Shopper store secret, as cpanel enrolment leaves it. */
function staffWithStoreSecret(): array
{
    $secret = (new Google2FA)->generateSecretKey();
    $user = User::factory()->create([
        'email' => 'fv-2fa-'.Str::lower(Str::random(8)).'@example.com',
        'email_verified_at' => now(),
        'store_two_factor_secret' => encrypt($secret),
    ]);
    $user->assignRole('administrator');

    return ['id' => $user->id, 'email' => $user->email, 'password' => 'password', 'secret' => $secret];
}

function deleteUser(string $email): array
{
    $user = User::query()->where('email', $email)->firstOrFail();
    $id = $user->id;
    $user->tokens()->delete();
    DB::table('sessions')->where('user_id', $id)->delete();
    $user->roles()->detach();
    $user->delete();

    return [
        'deleted' => $id,
        'user_rows' => User::query()->whereKey($id)->count(),
        'role_rows' => DB::table('model_has_roles')->where('model_id', $id)->where('model_type', (new User)->getMorphClass())->count(),
    ];
}

function restoreSettings(array $settings): bool
{
    foreach ($settings as $key => $row) {
        if ($row === null) {
            Setting::query()->where('key', $key)->delete();
        } else {
            Setting::query()->updateOrCreate(['key' => $key], $row);
        }
        Cache::forget("shopper-setting.{$key}");
    }

    return true;
}

function order(string $number): array
{
    $order = Order::query()->where('number', $number)->firstOrFail();

    return [
        'id' => $order->id,
        'number' => $order->number,
        'status' => $order->status?->value,
        'payment_status' => $order->payment_status?->value,
        'payment_method_id' => $order->payment_method_id,
        'price_amount' => $order->price_amount,
        'discount_id' => $order->discount_id,
        'discount_code' => $order->discount_code,
        'discount_type' => $order->discount_type,
        'discount_value_at_apply' => $order->discount_value_at_apply,
        'metadata' => is_string($order->metadata) ? json_decode($order->metadata, true) : $order->metadata,
        'transactions' => DB::table('sh_payment_transactions')->where('order_id', $order->id)->orderBy('id')->get(['id', 'driver', 'type', 'status', 'amount', 'payment_method_id']),
    ];
}

/** What the CSA module has written or queued: its outbox rows, queued CSA jobs and failed jobs. */
function csaState(): array
{
    return [
        'csa_sync_records' => DB::table('csa_sync_records')->count(),
        'queued_csa_jobs' => DB::table('jobs')->where('payload', 'like', '%Csa%')->count(),
        'failed_jobs' => DB::table('failed_jobs')->count(),
        'failed_csa_jobs' => DB::table('failed_jobs')->where('payload', 'like', '%Csa%')->count(),
        'csa_settings_row' => Setting::query()->where('key', 'csa_settings')->exists(),
    ];
}

$result = match ($argv[1] ?? '') {
    'carrier' => DB::table('sh_carriers')->where('slug', $argv[2])->first(['id', 'name', 'slug', 'driver', 'is_enabled']),
    'carrier-set' => DB::table('sh_carriers')->where('slug', $argv[2])->update(['is_enabled' => $argv[3] === 'true', 'updated_at' => now()]),
    'carrier-options' => DB::table('sh_carrier_options')->orderBy('id')->get(['id', 'name', 'price', 'carrier_id', 'zone_id', 'is_enabled']),
    'carrier-option-delete' => DB::table('sh_carrier_options')->where('name', $argv[2])->delete(),
    'payment-method' => DB::table('sh_payment_methods')->where('slug', $argv[2])->first(['id', 'title', 'slug', 'driver', 'is_enabled']),
    'payment-method-set' => DB::table('sh_payment_methods')->where('slug', $argv[2])->update(['is_enabled' => $argv[3] === 'true', 'updated_at' => now()]),
    'tax-zone' => TaxZone::query()->whereNull('province_code')->whereRelation('country', 'cca2', 'ID')->firstOrFail(['id', 'is_tax_inclusive']),
    'user-state' => (static function () use ($argv): ?array {
        $user = User::query()->whereKey((int) $argv[2])->first();

        return $user === null ? null : [
            'id' => $user->id,
            'email' => $user->email,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'phone_number' => $user->phone_number,
            'roles' => $user->getRoleNames()->all(),
            'addresses' => DB::table('sh_user_addresses')->where('user_id', $user->id)->count(),
            'tokens' => $user->tokens()->count(),
            'sessions' => DB::table('sessions')->where('user_id', $user->id)->count(),
            'orders' => Order::query()->where('customer_id', $user->id)->count(),
        ];
    })(),
    'user-id' => User::query()->where('email', $argv[2])->value('id'),
    'delivered-purchase' => (static function (): array {
        $customer = customer();
        $product = product(175000, 10);
        $order = Order::factory()->create([
            'customer_id' => $customer['id'],
            'status' => 'completed',
            'payment_status' => 'paid',
            'shipping_status' => 'delivered',
            'price_amount' => 175000,
        ]);
        DB::table('sh_order_items')->insert([
            'order_id' => $order->id,
            'name' => $product['name'],
            'sku' => 'FV-'.$product['id'],
            'product_type' => (new Product)->getMorphClass(),
            'product_id' => $product['id'],
            'quantity' => 1,
            'unit_price_amount' => 175000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['customer' => $customer, 'product' => $product, 'order' => $order->number];
    })(),
    'review' => DB::table('sh_reviews')->where('reviewrateable_id', (int) $argv[2])->where('reviewrateable_type', (new Product)->getMorphClass())->orderByDesc('id')->first(['id', 'rating', 'title', 'approved', 'author_id']),
    'review-reports' => DB::table('review_reports')->where('review_id', (int) $argv[2])->get(['id', 'user_id', 'reason']),
    'staff' => (static function () use ($argv): array {
        $user = User::factory()->create([
            'email' => 'fv-staff-'.Str::lower(Str::random(8)).'@example.com',
            'email_verified_at' => now(),
        ]);
        $user->assignRole((string) $argv[2]);

        if (isset($argv[3])) {
            $user->givePermissionTo(explode(',', $argv[3]));
        }

        return ['id' => $user->id, 'email' => $user->email, 'password' => 'password', 'finance' => $user->can('finance.view_dashboard'), 'override' => $user->can('orders.override_allocation')];
    })(),
    'order' => order((string) $argv[2]),
    'discount' => Discount::query()->where('code', $argv[2])->firstOrFail(['id', 'code', 'type', 'value', 'total_use', 'is_active', 'start_at', 'end_at', 'apply_to', 'eligibility', 'min_required']),
    'discount-deactivate' => Discount::query()->where('code', $argv[2])->update(['is_active' => false]),
    'csa-state' => csaState(),
    'legal-state' => (static fn (App\Support\LegalContent $legal): array => ['draft' => $legal->isDraft(), 'support_contact' => $legal->hasSupportContact(), 'publishable' => $legal->publishable()])(app(App\Support\LegalContent::class)),
    'legal-rows' => DB::table('sh_legals')->orderBy('id')->get(),
    'legal-restore' => (static function () use ($argv): bool {
        DB::table('sh_legals')->delete();
        foreach (json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR) as $row) {
            DB::table('sh_legals')->insert($row);
        }

        return true;
    })(),
    'customer' => customer(),
    'product' => product((int) ($argv[2] ?? 200000), (int) ($argv[3] ?? 20)),
    'inventories' => Inventory::query()->orderBy('id')->get(['id', 'name', 'is_default', 'priority']),
    'stock' => Product::query()->findOrFail($argv[2])->stockInventory((int) $argv[3]),
    'stock-add' => (static function () use ($argv): bool { Product::query()->findOrFail($argv[2])->mutateStock((int) $argv[3], (int) $argv[4]); return true; })(),
    'shipments' => OrderShipment::query()->where('order_id', $argv[2])->with('lines')->orderBy('id')
        ->get(['id', 'order_id', 'inventory_id', 'status', 'awb', 'tracking_number', 'cost', 'carrier_code', 'service_code']),
    'shipment-set' => OrderShipment::query()->whereKey($argv[2])->update([$argv[3] => $argv[4] === 'null' ? null : $argv[4]]),
    'override-logs' => AllocationOverrideLog::query()->with('actor:id,email')->where('order_id', $argv[2])->orderBy('id')->get(),
    'staff-2fa' => staffWithStoreSecret(),
    'delete-user' => deleteUser((string) $argv[2]),
    'user-exists' => User::query()->where('email', $argv[2])->exists(),
    'setting' => Setting::query()->whereIn('key', array_slice($argv, 2))->pluck('value', 'key'),
    'settings-backup' => collect(array_slice($argv, 2))->mapWithKeys(fn ($key) => [$key => Setting::query()->where('key', $key)->first()?->only(['display_name', 'value', 'locked'])]),
    'settings-restore' => restoreSettings(json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR)),
    'config' => collect(array_slice($argv, 2))->mapWithKeys(fn ($key) => [$key => config($key)]),
    default => throw new InvalidArgumentException('Unknown fixture operation.'),
};

echo json_encode($result, JSON_THROW_ON_ERROR);
