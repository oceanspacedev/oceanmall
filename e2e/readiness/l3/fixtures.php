<?php

declare(strict_types=1);

use App\Integrations\Csa\Models\CsaSyncRecord;
use App\Models\AllocationOverrideLog;
use App\Models\DiscountRedemption;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\InventoryHistory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\Setting;
use Shopper\Core\Models\TaxZone;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! app()->isLocal() || ! str_starts_with(DB::connection()->getDatabaseName(), 'oceanmall_l3_')) {
    throw new RuntimeException('Use the disposable L3 PostgreSQL database.');
}

function customer(): array
{
    $user = User::factory()->create([
        'email' => Str::uuid().'@example.com',
        'email_verified_at' => now(),
    ]);

    return ['id' => $user->id, 'email' => $user->email, 'token' => $user->createToken('readiness')->plainTextToken];
}

function product(int $amount = 200000, int $stock = 20, ?int $second = null): array
{
    $product = Product::factory()->standard()->create([
        'name' => 'Readiness '.Str::random(10),
        'is_visible' => true,
        'published_at' => now()->subDay(),
        'weight_value' => 500,
        'weight_unit' => 'g',
        'allow_backorder' => false,
        'security_stock' => 0,
    ]);
    $inventory = Inventory::query()->where('is_default', true)->firstOrFail();
    $product->mutateStock($inventory->id, $stock);

    if ($second !== null) {
        $product->mutateStock($second, 3);
    }

    $product->prices()->create([
        'currency_id' => Currency::query()->where('code', 'IDR')->value('id'),
        'amount' => $amount,
    ]);

    return ['id' => $product->id, 'name' => $product->name, 'slug' => $product->slug, 'inventory' => $inventory->id];
}

function code(array $attributes = []): Discount
{
    return Discount::query()->create($attributes + [
        'code' => 'L3'.Str::upper(Str::random(10)),
        'type' => 'percentage',
        'value' => 15,
        'apply_to' => 'order',
        'eligibility' => 'everyone',
        'min_required' => 'none',
        'is_active' => true,
        'start_at' => now()->subDay(),
    ]);
}

function promotions(): array
{
    $customer = customer();
    $other = customer();
    $product = product();
    $scoped = code(['apply_to' => 'products']);
    $scoped->items()->create(['condition' => 'apply_to', 'discountable_type' => (new Product)->getMorphClass(), 'discountable_id' => $product['id']]);
    $eligible = code(['eligibility' => 'customers']);
    $eligible->items()->create(['condition' => 'eligibility', 'discountable_type' => (new User)->getMorphClass(), 'discountable_id' => $customer['id']]);
    $perUser = code(['usage_limit_per_user' => true]);
    $order = Order::factory()->create(['customer_id' => $customer['id'], 'discount_id' => $perUser->id]);
    DiscountRedemption::record($perUser->id, $order->id, $customer['email']);

    return [
        'customer' => $customer,
        'other' => $other,
        'product' => $product,
        'extra' => product(),
        'cheap' => product(10000),
        'codes' => [
            'product' => $scoped->code,
            'customer' => $eligible->code,
            'amount' => code(['min_required' => 'price', 'min_required_value' => 600000])->code,
            'quantity' => code(['min_required' => 'quantity', 'min_required_value' => 3])->code,
            'disabled' => code(['is_active' => false])->code,
            'future' => code(['start_at' => now()->addDay()])->code,
            'expired' => code(['end_at' => now()->subHour()])->code,
            'global' => code(['usage_limit' => 1, 'total_use' => 1])->code,
            'perUser' => $perUser->code,
        ],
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

$result = match ($argv[1] ?? '') {
    'customer' => customer(),
    'product' => product((int) ($argv[2] ?? 200000), (int) ($argv[3] ?? 20), isset($argv[4]) ? (int) $argv[4] : null),
    'promotions' => promotions(),
    'discount' => Discount::query()->where('code', $argv[2])->firstOrFail(['id', 'value', 'total_use']),
    'inventory' => Inventory::query()->where('is_default', true)->firstOrFail(['id', 'name', 'latitude', 'longitude']),
    'inventory-named' => Inventory::query()->with('country:id,cca2')->where('name', $argv[2])->firstOrFail(['id', 'name', 'latitude', 'longitude', 'country_id', 'priority']),
    'order' => Order::query()->where('number', $argv[2])->firstOrFail(['id', 'number', 'price_amount', 'discount_amount', 'discount_id']),
    'shipments' => OrderShipment::query()->where('order_id', $argv[2])->with('lines')->orderBy('inventory_id')->get(),
    'override-logs' => AllocationOverrideLog::query()->with('actor:id,email')->where('order_id', $argv[2])->get(),
    'stock' => Product::query()->findOrFail($argv[2])->stockInventory((int) $argv[3]),
    'variant' => ProductVariant::factory()->for(Product::query()->findOrFail($argv[2]))->create(['name' => 'Readiness Variant', 'sku' => Str::random(10)])->only(['id', 'name']),
    'history' => InventoryHistory::query()->where('stockable_type', $argv[2])->where('stockable_id', $argv[3])->orderBy('id')->get(['quantity', 'old_quantity', 'user_id', 'description']),
    'setting' => Setting::query()->whereIn('key', array_slice($argv, 2))->pluck('value', 'key'),
    'settings-backup' => collect(array_slice($argv, 2))->mapWithKeys(fn ($key) => [$key => Setting::query()->where('key', $key)->first()?->only(['display_name', 'value', 'locked'])]),
    'settings-restore' => restoreSettings(json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR)),
    'tax-zone' => TaxZone::query()->whereNull('province_code')->whereRelation('country', 'cca2', 'ID')->firstOrFail(['id', 'is_tax_inclusive']),
    'invoice-fixture' => Order::factory()->create([
        'customer_id' => customer()['id'],
        'status' => 'completed',
        'shipping_status' => 'shipped',
        'payment_status' => 'paid',
        'price_amount' => 222000,
        'created_at' => now(),
    ])->only(['id', 'number']),
    'csa' => CsaSyncRecord::query()->count(),
    'clear-coupon-limit' => (static function () use ($argv): bool {
        $id = (string) $argv[2];
        foreach ([$id, '127.0.0.1'] as $bucket) {
            foreach (['minute:', 'day:'] as $prefix) {
                RateLimiter::clear(md5('coupon'.$prefix.$bucket));
            }
        }

        return true;
    })(),
    'staff-otp' => [
        'code' => (new PragmaRX\Google2FA\Google2FA)->getCurrentOtp(decrypt(
            (string) User::query()->where('email', $argv[2])->firstOrFail()->store_two_factor_secret,
        )),
    ],
    default => throw new InvalidArgumentException('Unknown fixture operation.'),
};

echo json_encode($result, JSON_THROW_ON_ERROR);
