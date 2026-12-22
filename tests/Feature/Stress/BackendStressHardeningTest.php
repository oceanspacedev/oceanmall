<?php

declare(strict_types=1);

namespace Tests\Feature\Stress;

use App\Actions\Account\UploadPaymentProof;
use App\Actions\Orders\GenerateInvoiceNumber;
use App\Http\Middleware\BindCustomerWebCart;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Payment\Drivers\ConfirmFirstStripeDriver;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Channel;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\Zone;
use Shopper\Core\Taxes\SystemTaxProvider;
use Shopper\Core\Taxes\TaxCalculator;
use Shopper\Stripe\StripeDriver;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class BackendStressHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_stateless_routes_and_webhooks_do_not_use_web_session_middleware(): void
    {
        $statelessNames = [
            'sitemap',
            'webhooks.stripe',
            'webhooks.komerce.payment',
            'webhooks.komerce.delivery',
            'webhooks.komerce.qrisly',
            'webhooks.midtrans.notification',
            'webhooks.xendit.invoice',
            'webhooks.biteship.order',
            'webhooks.kiriminaja.callback',
            'payment.return.mobile',
        ];

        foreach ($statelessNames as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "Route {$name} must exist");
            $effective = app('router')->gatherRouteMiddleware($route);
            $this->assertNotContains(StartSession::class, $effective, "Stateless route {$name} must not start sessions");
            $this->assertNotContains(BindCustomerWebCart::class, $effective, "Stateless route {$name} must not run BindCustomerWebCart");
            $this->assertNotContains(HandleInertiaRequests::class, $effective, "Stateless route {$name} must not run HandleInertiaRequests");
        }
    }

    public function test_non_numeric_web_route_ids_return_404_never_500(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->patchJson('/cart/not-a-number', ['quantity' => 1])
            ->assertNotFound();

        $this->actingAs($user)
            ->deleteJson('/cart/not-a-number')
            ->assertNotFound();

        $this->actingAs($user)
            ->get('/account/orders/not-a-number')
            ->assertNotFound();

        $this->actingAs($user)
            ->deleteJson('/account/addresses/not-a-number')
            ->assertNotFound();

        $this->actingAs($user)
            ->get('/checkout/success/not-a-number')
            ->assertNotFound();
    }

    public function test_rate_limiters_are_isolated_across_web_routes(): void
    {
        $this->sellInRupiah();
        $user = User::factory()->create();
        $product = $this->makePublishedProduct('rate-limit-iso-prod', 50000, 100);

        $order = Order::query()->create([
            'number' => 'ORD-RL-ISO-001',
            'price_amount' => 50000,
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'currency_code' => 'IDR',
            'customer_id' => $user->id,
        ]);

        // Fire 15 cart adds (previously shared unnamed throttle counter with sync-payment & reviews).
        for ($i = 0; $i < 15; $i++) {
            $this->actingAs($user)->post('/cart', [
                'product_id' => $product->id,
                'quantity' => 1,
            ]);
        }

        // Unrelated routes must NOT return 429 after cart bursts.
        $syncResponse = $this->actingAs($user)->post("/account/orders/{$order->public_id}/sync-payment");
        $this->assertNotSame(429, $syncResponse->getStatusCode(), 'Cart traffic must not rate-limit sync-payment');

        $reviewResponse = $this->actingAs($user)->post("/shop/{$product->slug}/reviews", [
            'rating' => 5,
            'content' => 'Isolated limiter test',
        ]);
        $this->assertNotSame(429, $reviewResponse->getStatusCode(), 'Cart traffic must not rate-limit reviews');
    }

    public function test_no_webhook_route_uses_unnamed_numeric_throttle(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'webhooks/')) {
                continue;
            }

            foreach ($route->gatherMiddleware() as $mw) {
                if (is_string($mw) && str_starts_with($mw, 'throttle:')) {
                    $this->assertDoesNotMatchRegularExpression(
                        '/^throttle:\d+,\d+$/',
                        $mw,
                        "Webhook {$route->uri()} must use a named rate limiter, not unnamed {$mw}",
                    );
                }
            }
        }
    }

    public function test_storefront_catalog_pages_stay_free_of_media_n_plus_one(): void
    {
        $this->sellInRupiah();
        $currency = Currency::query()->where('code', 'IDR')->firstOrFail();
        $country = Country::query()->firstOrCreate(
            ['cca2' => 'ID'],
            ['name' => 'Indonesia', 'name_official' => 'Republic of Indonesia', 'region' => 'Asia', 'subregion' => 'South-Eastern Asia', 'cca3' => 'IDN', 'flag' => '🇮🇩', 'latitude' => -6.2, 'longitude' => 106.8, 'currencies' => ['IDR'], 'phone_calling_code' => ['+62']],
        );
        $inv = Inventory::query()->firstOrCreate(
            ['code' => 'main-wh'],
            [
                'name' => 'Main Warehouse',
                'email' => 'wh@example.com',
                'street_address' => 'Jl. Gudang 1',
                'city' => 'Cirebon',
                'postal_code' => '45122',
                'country_id' => $country->id,
                'is_default' => true,
            ],
        );

        $brands = [];
        for ($b = 1; $b <= 6; $b++) {
            $brands[] = Brand::query()->create(['name' => "Brand {$b}", 'slug' => "brand-n1-{$b}", 'is_enabled' => true, 'position' => $b]);
        }
        $categories = [];
        for ($c = 1; $c <= 6; $c++) {
            $categories[] = Category::query()->create(['name' => "Cat {$c}", 'slug' => "cat-n1-{$c}", 'is_enabled' => true, 'position' => $c]);
        }

        $sampleProduct = null;
        for ($i = 1; $i <= 10; $i++) {
            $p = Product::query()->create([
                'name' => "Multi Variant Prod {$i}",
                'slug' => "multi-var-prod-{$i}",
                'sku' => "MVP-{$i}",
                'type' => ProductType::Variant,
                'is_visible' => true,
                'featured' => true,
                'published_at' => now()->subDay(),
                'brand_id' => $brands[$i % count($brands)]->id,
            ]);
            $p->categories()->attach($categories[$i % count($categories)]->id);
            $sampleProduct ??= $p;

            for ($v = 1; $v <= 4; $v++) {
                $variant = ProductVariant::query()->create([
                    'name' => "Var {$i}-{$v}",
                    'sku' => "MVV-{$i}-{$v}",
                    'product_id' => $p->id,
                    'position' => $v,
                ]);
                $variant->prices()->create([
                    'currency_id' => $currency->id,
                    'amount' => 100000 + ($v * 5000),
                    'compare_amount' => 150000,
                ]);
                DB::table(shopper_table('inventory_histories'))->insert([
                    'stockable_type' => $variant->getMorphClass(),
                    'stockable_id' => $variant->id,
                    'inventory_id' => $inv->id,
                    'quantity' => 10,
                    'old_quantity' => 0,
                    'created_at' => now()->subHour(),
                    'updated_at' => now()->subHour(),
                ]);
            }
        }

        $countMediaQueries = static function (callable $action): array {
            $total = 0;
            $media = 0;
            $stock = 0;
            DB::listen(static function (QueryExecuted $q) use (&$total, &$media, &$stock): void {
                $total++;
                $sql = strtolower($q->sql);
                if (str_contains($sql, 'from "media"') || str_contains($sql, 'from `media`')) {
                    $media++;
                }
                if (str_contains($sql, 'inventory_histories')) {
                    $stock++;
                }
            });
            $action();

            return ['total' => $total, 'media' => $media, 'stock' => $stock];
        };

        $shopCounts = $countMediaQueries(fn () => $this->get('/shop?promo=1')->assertOk());
        $this->assertLessThanOrEqual(4, $shopCounts['media'], 'GET /shop?promo=1 must not fire per-variant/per-brand media N+1 queries');

        $apiCats = $countMediaQueries(fn () => $this->getJson('/api/v1/catalog/categories')->assertOk());
        $this->assertLessThanOrEqual(3, $apiCats['media'], 'GET /api/v1/catalog/categories must eager-load brand media');

        $apiProd = $countMediaQueries(fn () => $this->getJson("/api/v1/catalog/products/{$sampleProduct->slug}")->assertOk());
        $this->assertLessThanOrEqual(2, $apiProd['stock'], 'GET /api/v1/catalog/products/{slug} must reuse batch-preloaded real_stock');
    }

    public function test_api_mark_all_notifications_read_uses_single_bulk_update(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $rows = [];
        for ($i = 0; $i < 30; $i++) {
            $rows[] = [
                'id' => (string) Str::uuid(),
                'type' => 'App\\Notifications\\OrderStatusNotification',
                'notifiable_type' => $user->getMorphClass(),
                'notifiable_id' => $user->id,
                'data' => json_encode(['title' => "Notif {$i}"]),
                'read_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        DB::table('notifications')->insert($rows);

        $updateCount = 0;
        DB::listen(static function (QueryExecuted $q) use (&$updateCount): void {
            if (str_starts_with(strtolower(trim($q->sql)), 'update') && str_contains(strtolower($q->sql), 'notifications')) {
                $updateCount++;
            }
        });

        $this->postJson('/api/v1/notifications/read-all')->assertOk();

        $this->assertSame(1, $updateCount, 'markAllRead must execute a single bulk UPDATE, not 30 N+1 UPDATEs');
        $this->assertSame(0, DatabaseNotification::query()->where('notifiable_id', $user->id)->whereNull('read_at')->count());
    }

    public function test_generate_invoice_number_handles_cold_month_sequentially(): void
    {
        $user = User::factory()->create();
        $o1 = Order::query()->create([
            'number' => 'ORD-INV-SEQ-1',
            'price_amount' => 100000,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'currency_code' => 'IDR',
            'customer_id' => $user->id,
            'paid_at' => '2030-05-01 00:00:01',
        ]);
        $o2 = Order::query()->create([
            'number' => 'ORD-INV-SEQ-2',
            'price_amount' => 100000,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'currency_code' => 'IDR',
            'customer_id' => $user->id,
            'paid_at' => '2030-05-01 00:00:02',
        ]);

        $gen = resolve(GenerateInvoiceNumber::class);
        $n1 = $gen->handle($o1);
        $n2 = $gen->handle($o2);

        $this->assertSame('INV-203005-00001', $n1);
        $this->assertSame('INV-203005-00002', $n2);
    }

    public function test_octane_flushes_stateful_shopper_tax_singletons_and_appearance_resets(): void
    {
        $flush = (array) config('octane.flush', []);
        $this->assertContains(TaxCalculator::class, $flush);
        $this->assertContains(SystemTaxProvider::class, $flush);

        $middleware = new HandleAppearance;
        $request = Request::create('/', 'GET', [], ['appearance' => 'dark']);

        $seenDuringRequest = null;
        $middleware->handle($request, static function () use (&$seenDuringRequest): Response {
            $seenDuringRequest = View::shared('appearance');

            return new Response('ok');
        });

        $this->assertSame('dark', $seenDuringRequest);
        $this->assertSame('light', View::shared('appearance'), 'HandleAppearance must reset View::share() after the request finishes');
    }

    public function test_stripe_attach_order_does_not_call_stripe_if_transaction_rolls_back(): void
    {
        $user = User::factory()->create();
        $order = Order::query()->create([
            'number' => 'ORD-STRIPE-TX-1',
            'price_amount' => 100000,
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'currency_code' => 'IDR',
            'customer_id' => $user->id,
        ]);

        // Invalid secret key would attempt an external network call if run synchronously
        // inside the transaction; because it is deferred to DB::afterCommit(), rolling
        // back must skip it completely and leave no PaymentTransaction row.
        $driver = new ConfirmFirstStripeDriver(
            new StripeDriver('sk_test_fake', 'pk_test_fake', ''),
            'sk_test_fake',
            'pk_test_fake',
        );

        try {
            DB::transaction(static function () use ($driver, $order): void {
                $driver->attachOrder($order, 'pi_rollback_test', PaymentStatus::Paid);
                throw new \RuntimeException('Simulated rollback');
            });
        } catch (\RuntimeException) {
            // Expected rollback
        }

        $this->assertDatabaseMissing(shopper_table('payment_transactions'), [
            'order_id' => $order->id,
            'reference' => 'pi_rollback_test',
        ]);
    }

    public function test_upload_payment_proof_enforces_pending_cap_and_cleans_up_on_refusal(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $bankMethod = PaymentMethod::query()->create([
            'title' => 'Transfer Bank Manual',
            'slug' => 'bank-transfer',
            'driver' => 'manual',
            'is_enabled' => true,
        ]);
        $order = Order::query()->create([
            'number' => 'ORD-PROOF-CAP-1',
            'price_amount' => 100000,
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'currency_code' => 'IDR',
            'customer_id' => $user->id,
            'payment_method_id' => $bankMethod->id,
        ]);

        $uploader = new UploadPaymentProof;
        for ($i = 1; $i <= UploadPaymentProof::MAX_PENDING_PER_ORDER; $i++) {
            $uploader->handle($order, $user, UploadedFile::fake()->image("proof-{$i}.jpg"));
        }

        $filesBefore = count(Storage::disk('local')->allFiles("payment-proofs/{$order->id}"));
        $this->assertSame(UploadPaymentProof::MAX_PENDING_PER_ORDER, $filesBefore);

        try {
            $uploader->handle($order, $user, UploadedFile::fake()->image('proof-overflow.jpg'));
            $this->fail('Expected ValidationException when pending payment proof cap is reached');
        } catch (ValidationException) {
            // Expected
        }

        $filesAfter = count(Storage::disk('local')->allFiles("payment-proofs/{$order->id}"));
        $this->assertSame($filesBefore, $filesAfter, 'Rejected upload must delete its newly stored file');
    }

    public function test_optional_sanctum_auth_runs_before_throttle_so_shared_nat_users_get_per_user_limits(): void
    {
        $this->sellInRupiah();
        $product = $this->makePublishedProduct('nat-coupon-prod', 100000, 100);
        Discount::query()->create([
            'is_active' => true,
            'code' => 'NAT10',
            'type' => 'percentage',
            'value' => 10,
            'apply_to' => 'order',
            'min_required' => 'none',
            'eligibility' => 'everyone',
            'start_at' => now()->subDay(),
            'end_at' => now()->addDay(),
        ]);

        // 8 distinct mobile users behind the exact same IP (127.0.0.1) applying a coupon
        // must NOT trip the 5/min per-user coupon limit!
        for ($i = 1; $i <= 8; $i++) {
            Auth::forgetGuards();
            $buyer = User::factory()->create();
            $token = $buyer->createToken('mobile')->plainTextToken;
            $headers = ['Authorization' => "Bearer {$token}"];

            $this->withHeaders($headers)
                ->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1])
                ->assertOk();

            $res = $this->withHeaders($headers)
                ->postJson('/api/v1/cart/coupon', ['code' => 'NAT10']);

            $this->assertNotSame(429, $res->getStatusCode(), "Distinct buyer #{$i} behind shared IP must not be 429-throttled by earlier buyers");
            $res->assertOk();
        }
    }

    private function makePublishedProduct(string $slug, int $price, int $stock): Product
    {
        $currency = Currency::query()->where('code', 'IDR')->firstOrFail();
        $country = Country::query()->firstOrCreate(
            ['cca2' => 'ID'],
            ['name' => 'Indonesia', 'name_official' => 'Republic of Indonesia', 'region' => 'Asia', 'subregion' => 'South-Eastern Asia', 'cca3' => 'IDN', 'flag' => '🇮🇩', 'latitude' => -6.2, 'longitude' => 106.8, 'currencies' => ['IDR'], 'phone_calling_code' => ['+62']],
        );
        $inv = Inventory::query()->firstOrCreate(
            ['code' => 'default-wh'],
            [
                'name' => 'Default WH',
                'email' => 'wh@example.com',
                'street_address' => 'Jl. Gudang 2',
                'city' => 'Cirebon',
                'postal_code' => '45122',
                'country_id' => $country->id,
                'is_default' => true,
            ],
        );
        $channel = Channel::query()->firstOrCreate(
            ['slug' => 'web-store'],
            ['name' => 'Web Store', 'is_enabled' => true, 'is_default' => true],
        );
        $zone = Zone::query()->firstOrCreate(
            ['code' => 'ID'],
            ['name' => 'Indonesia', 'is_enabled' => true, 'currency_id' => $currency->id],
        );
        $zone->countries()->syncWithoutDetaching([$country->id]);

        $product = Product::query()->create([
            'name' => "Product {$slug}",
            'slug' => $slug,
            'sku' => strtoupper($slug),
            'type' => ProductType::Standard,
            'is_visible' => true,
            'published_at' => now()->subDay(),
        ]);
        $product->channels()->attach($channel->id);
        $product->prices()->create(['currency_id' => $currency->id, 'amount' => $price]);
        DB::table(shopper_table('inventory_histories'))->insert([
            'stockable_type' => $product->getMorphClass(),
            'stockable_id' => $product->id,
            'inventory_id' => $inv->id,
            'quantity' => $stock,
            'old_quantity' => 0,
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ]);

        return $product;
    }
}
