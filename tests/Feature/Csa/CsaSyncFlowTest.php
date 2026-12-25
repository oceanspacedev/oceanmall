<?php

declare(strict_types=1);

namespace Tests\Feature\Csa;

use App\Actions\Account\ConfirmOrderReceived;
use App\Actions\Orders\RecordOrderRefund;
use App\Integrations\Csa\Actions\CancelOrderInCsa;
use App\Integrations\Csa\Actions\SyncOrderToCsa;
use App\Integrations\Csa\Exceptions\CsaApiException;
use App\Integrations\Csa\Jobs\CancelOrderInCsaJob;
use App\Integrations\Csa\Jobs\SyncOrderToCsaJob;
use App\Integrations\Csa\Livewire\CsaOrderSync;
use App\Integrations\Csa\Models\CsaSyncRecord;
use App\Integrations\Csa\Support\CsaSettings;
use App\Livewire\Shopper\Dashboard\TopSellingProducts;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\User;
use App\Support\OrderRefunds;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Livewire\Livewire;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Events\Orders\OrderCancelled;
use Shopper\Core\Events\Orders\OrderCompleted;
use Shopper\Core\Events\Orders\OrderPaid;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderAddress;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\PaymentMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CsaSyncFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('csa.base_url', 'https://csa-core.example.invalid/api');
        config()->set('csa.secret_key', 'csa-secret-test-key');
        config()->set('csa.enabled', true);
        config()->set('csa.api_type', 'bjual_x');
        config()->set('csa.trigger', 'on_paid');
        config()->set('csa.auto_cancel', true);
        config()->set('csa.default_bank_code', 'KTOKO');
        config()->set('csa.shipping_reason_code', 'R-ONGKIR');
        config()->set('csa.bank_map', ['komerce-va-bca' => 'BBCA1']);
        config()->set('csa.warehouse_map', ['oceanmall-cirebon' => 'GDG01']);

        resolve(CsaSettings::class)->flush();
    }

    public function test_bjual_add_posts_exact_spec_payload_satisfies_crosscheck_and_is_idempotent(): void
    {
        $order = $this->createPaidOrder(
            unitPrice: 150_000,
            qty: 2,
            lineDiscount: 20_000,
            headerDiscount: 10_000,
            shippingCost: 15_000,
        );
        // Expected grand total: (150_000 * 2 - 20_000) - 10_000 + 15_000 = 285_000.

        $captured = null;

        Http::fake([
            'https://csa-core.example.invalid/api/bjual_x' => function (Request $request) use (&$captured) {
                $captured = $request;

                return Http::response([
                    'result' => true,
                    'onsuccess' => [
                        'csiteid' => 'PUSAT',
                        'ccusid' => 'CUST-OM',
                        'ccusnam' => 'OCEANMALL ONLINE',
                        'cwhseid' => 'GDG01',
                        'cconum' => 'BJ-202612-0001',
                    ],
                ], 200);
            },
        ]);

        $record = resolve(SyncOrderToCsa::class)->handle($order);

        $this->assertNotNull($captured);
        $this->assertSame('csa-secret-test-key', $captured->header('secretkey')[0] ?? null);

        $body = $captured->data();
        $this->assertSame('add', $body['action']);
        $this->assertSame('', $body['bjualHeaderInfo']['ccusid']); // SecretKey context
        $this->assertSame('GDG01', $body['bjualHeaderInfo']['cwhseid']);
        $this->assertSame($order->number, $body['bjualHeaderInfo']['ctrxnum_pos']);
        $this->assertSame(10_000, $body['bjualHeaderInfo']['nrpdisc']);
        $this->assertSame(15_000, $body['bjualHeaderInfo']['nadj']);
        $this->assertSame('R-ONGKIR', $body['bjualHeaderInfo']['creason']);

        // Line items
        $this->assertCount(1, $body['lineItemsInfo']);
        $line = $body['lineItemsInfo'][0];
        $this->assertSame(1, $line['nline']);
        $this->assertSame('SKU-RAPA-01', $line['cstocode']);
        $this->assertSame(2, $line['nqjual']);
        $this->assertSame(150_000, $line['nhrgjua']);
        $this->assertSame(20_000, $line['nrpdisc']);

        // Exact CSA crosscheck invariant (spec page 4)
        $itemsNet = ($line['nhrgjua'] * $line['nqjual']) - ($line['nrpdisc'] ?? 0);
        $expectedPay = $itemsNet - ($body['bjualHeaderInfo']['nrpdisc'] ?? 0) + ($body['bjualHeaderInfo']['nadj'] ?? 0) + ($body['bjualHeaderInfo']['nadj2'] ?? 0);
        $this->assertSame(285_000, $expectedPay);
        $this->assertSame($expectedPay, $body['paymentInfo'][0]['namount']);
        $this->assertSame('BBCA1', $body['paymentInfo'][0]['cbnkid']);

        // Stored CSA identifiers
        $this->assertSame(CsaSyncRecord::STATUS_SYNCED, $record->status);
        $this->assertSame('PUSAT', $record->csa_site_id);
        $this->assertSame('CUST-OM', $record->csa_customer_id);
        $this->assertSame('BJ-202612-0001', $record->csa_document_number);

        // Idempotency: calling sync again must NOT send a second HTTP request
        $again = resolve(SyncOrderToCsa::class)->handle($order);
        $this->assertSame($record->id, $again->id);
        Http::assertSentCount(1);
    }

    public function test_bjual_cancel_sends_exact_stored_triple_from_add_response(): void
    {
        $order = $this->createPaidOrder();

        Http::fake([
            'https://csa-core.example.invalid/api/bjual_x' => Http::sequence()
                ->push([
                    'result' => true,
                    'onsuccess' => [
                        'csiteid' => 'PUSAT',
                        'ccusid' => 'CUST-OM',
                        'ccusnam' => 'OCEANMALL',
                        'cwhseid' => 'GDG01',
                        'cconum' => 'BJ-9991',
                    ],
                ], 200)
                ->push([
                    'result' => true,
                    'onsuccess' => [
                        'csiteid' => 'PUSAT',
                        'ccusid' => 'CUST-OM',
                        'ccusnam' => 'OCEANMALL',
                        'cconum' => 'BJ-9991',
                    ],
                ], 200),
        ]);

        resolve(SyncOrderToCsa::class)->handle($order);
        $cancelled = resolve(CancelOrderInCsa::class)->handle($order);

        $this->assertNotNull($cancelled);
        $this->assertSame(CsaSyncRecord::STATUS_CANCELLED, $cancelled->status);
        $this->assertNotNull($cancelled->cancelled_at);

        Http::assertSent(static function (Request $request) use ($order): bool {
            $data = $request->data();

            return ($data['action'] ?? null) === 'cancel'
                && ($data['bjualHeaderInfo']['ccusid'] ?? null) === 'CUST-OM'
                && ($data['bjualHeaderInfo']['ctrxnum_pos'] ?? null) === $order->number
                && ($data['bjualHeaderInfo']['cconum'] ?? null) === 'BJ-9991';
        });
    }

    public function test_bso_add_and_cancel_follow_spec_including_surat_jalan_failure(): void
    {
        config()->set('csa.api_type', 'bso_x');
        config()->set('csa.ppn_percent', 11);
        resolve(CsaSettings::class)->flush();

        $order = $this->createPaidOrder();

        Http::fake([
            'https://csa-core.example.invalid/api/bso_x' => Http::sequence()
                ->push([
                    'result' => true,
                    'onsuccess' => [
                        'csiteid' => 'PUSAT',
                        'ccusid' => 'CUST-OM',
                        'ccusnam' => 'OCEANMALL',
                        'csonum' => 'SO-2026-0042',
                    ],
                ], 200)
                ->push([
                    'result' => false,
                    'onfail' => [
                        'cerror' => 'SO sudah memiliki Surat Jalan dan Pengiriman',
                    ],
                ], 200),
        ]);

        $synced = resolve(SyncOrderToCsa::class)->handle($order);
        $this->assertSame(CsaSyncRecord::API_BSO, $synced->api_type);
        $this->assertSame('SO-2026-0042', $synced->csa_document_number);
        $this->assertSame($order->number, $synced->request_payload['soHeaderInfo']['ccustpo'] ?? null);
        $this->assertSame(11, (int) ($synced->request_payload['soHeaderInfo']['npctppn'] ?? 0));

        try {
            resolve(CancelOrderInCsa::class)->handle($order);
            $this->fail('Expected CsaApiException when CSA rejects cancel on HTTP 200 result=false');
        } catch (CsaApiException $e) {
            $this->assertFalse($e->retryable);
            $this->assertStringContainsString('Surat Jalan', $e->getMessage());
        }

        $synced->refresh();
        $this->assertSame(CsaSyncRecord::STATUS_CANCEL_FAILED, $synced->status);
        $this->assertStringContainsString('Surat Jalan', (string) $synced->last_error);

        Http::assertSent(static function (Request $request) use ($order): bool {
            $data = $request->data();

            return ($data['action'] ?? null) === 'cancel'
                && ($data['soHeaderInfo']['ccusid'] ?? null) === 'CUST-OM'
                && ($data['soHeaderInfo']['custpo'] ?? null) === $order->number
                && ($data['soHeaderInfo']['csonum'] ?? null) === 'SO-2026-0042';
        });
    }

    public function test_missing_bank_code_fails_fast_without_http_request(): void
    {
        config()->set('csa.default_bank_code', '');
        config()->set('csa.bank_map', []);
        resolve(CsaSettings::class)->flush();

        $order = $this->createPaidOrder();
        Http::fake();

        try {
            resolve(SyncOrderToCsa::class)->handle($order);
            $this->fail('Expected InvalidArgumentException for unmapped CSA bank code.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('cbnkid', $e->getMessage());
        }

        Http::assertNothingSent();

        $record = CsaSyncRecord::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame(CsaSyncRecord::STATUS_FAILED, $record->status);
    }

    public function test_lifecycle_events_dispatch_jobs_according_to_trigger_setting(): void
    {
        Queue::fake();
        $order = $this->createPaidOrder();

        // Trigger = on_paid
        event(new OrderPaid($order));
        Queue::assertPushed(SyncOrderToCsaJob::class, 1);

        // Trigger = on_completed ignores OrderPaid and reacts to OrderCompleted
        Queue::fake();
        config()->set('csa.trigger', 'on_completed');
        resolve(CsaSettings::class)->flush();

        event(new OrderPaid($order));
        Queue::assertNotPushed(SyncOrderToCsaJob::class);

        event(new OrderCompleted($order));
        Queue::assertPushed(SyncOrderToCsaJob::class, 1);

        // OrderCancelled dispatches CancelOrderInCsaJob only when order has a CSA record
        Queue::fake();
        event(new OrderCancelled($order));
        Queue::assertNotPushed(CancelOrderInCsaJob::class);

        CsaSyncRecord::query()->create([
            'order_id' => $order->id,
            'api_type' => CsaSyncRecord::API_BJUAL,
            'document_kind' => CsaSyncRecord::KIND_SALE,
            'pos_reference' => $order->number,
            'status' => CsaSyncRecord::STATUS_SYNCED,
            'csa_customer_id' => 'CUST-OM',
            'csa_document_number' => 'BJ-100',
        ]);

        event(new OrderCancelled($order));
        Queue::assertPushed(CancelOrderInCsaJob::class, 1);
    }

    public function test_a_running_queue_worker_syncs_each_order_with_the_settings_saved_before_its_job(): void
    {
        config()->set('csa.api_type', 'bso_x');
        config()->set('csa.ppn_percent', 11);

        $sentPpn = [];
        Http::fake([
            'https://csa-core.example.invalid/api/bso_x' => static function (Request $request) use (&$sentPpn) {
                $sentPpn[] = (int) ($request->data()['soHeaderInfo']['npctppn'] ?? 0);

                return Http::response([
                    'result' => true,
                    'onsuccess' => ['csiteid' => 'PUSAT', 'ccusid' => 'CUST-OM', 'ccusnam' => 'OCEANMALL', 'csonum' => 'SO-'.count($sentPpn)],
                ], 200);
            },
        ]);

        // One worker process handles both jobs, as `queue:work` does in production.
        // --memory: the test process itself is past the worker's 128 MB default.
        $runOneJob = fn () => $this->artisan('queue:work', ['connection' => 'database', '--max-jobs' => 1, '--stop-when-empty' => true, '--memory' => 2048])
            ->assertSuccessful();

        SyncOrderToCsaJob::dispatch($this->createPaidOrder()->id)->onConnection('database');
        $runOneJob();

        // Staff change the PPN on the cpanel page, served by another process.
        $cpanel = new CsaSettings;
        $cpanel->save(array_replace($cpanel->all(), ['ppn_percent' => 12]));

        SyncOrderToCsaJob::dispatch($this->createPaidOrder()->id)->onConnection('database');
        $runOneJob();

        $this->assertSame([11, 12], $sentPpn);
    }

    public function test_a_staff_save_that_lands_while_a_worker_reads_the_settings_reaches_the_next_job(): void
    {
        config()->set('csa.api_type', 'bso_x');
        config()->set('csa.ppn_percent', 11);

        $sentPpn = [];
        Http::fake([
            'https://csa-core.example.invalid/api/bso_x' => static function (Request $request) use (&$sentPpn) {
                $sentPpn[] = (int) ($request->data()['soHeaderInfo']['npctppn'] ?? 0);

                return Http::response([
                    'result' => true,
                    'onsuccess' => ['csiteid' => 'PUSAT', 'ccusid' => 'CUST-OM', 'ccusnam' => 'OCEANMALL', 'csonum' => 'SO-'.count($sentPpn)],
                ], 200);
            },
        ]);

        $first = $this->createPaidOrder();
        $second = $this->createPaidOrder();

        // Staff save PPN 12 from another process right after the first job read
        // the settings row (PPN 11) and before that job is done with it.
        $savedDuringRead = false;
        DB::listen(static function (QueryExecuted $query) use (&$savedDuringRead): void {
            if ($savedDuringRead || ! in_array(CsaSettings::SETTING_KEY, $query->bindings, true)) {
                return;
            }

            $savedDuringRead = true;
            $cpanel = new CsaSettings;
            $cpanel->save(array_replace($cpanel->all(), ['ppn_percent' => 12]));
        });

        $runOneJob = fn () => $this->artisan('queue:work', ['connection' => 'database', '--max-jobs' => 1, '--stop-when-empty' => true, '--memory' => 2048])
            ->assertSuccessful();

        SyncOrderToCsaJob::dispatch($first->id)->onConnection('database');
        $runOneJob();

        SyncOrderToCsaJob::dispatch($second->id)->onConnection('database');
        $runOneJob();

        $this->assertTrue($savedDuringRead);
        $this->assertSame([11, 12], $sentPpn);
    }

    public function test_csa_sync_pending_command_and_order_detail_livewire_card_work(): void
    {
        $adminRole = Role::query()->firstOrCreate([
            'name' => config('shopper.admin.roles.admin', 'administrator'),
            'guard_name' => 'web',
        ]);
        $admin = User::factory()->create();
        $admin->assignRole($adminRole);

        $order = $this->createPaidOrder();

        Http::fake([
            'https://csa-core.example.invalid/api/bjual_x' => Http::response([
                'result' => true,
                'onsuccess' => [
                    'csiteid' => 'PUSAT',
                    'ccusid' => 'CUST-OM',
                    'ccusnam' => 'OCEANMALL',
                    'cwhseid' => 'GDG01',
                    'cconum' => 'BJ-LIVEWIRE-1',
                ],
            ], 200),
        ]);

        $this->actingAs($admin);

        Livewire::test(CsaOrderSync::class, ['order' => $order])
            ->call('togglePayload')
            ->assertSee('bjualHeaderInfo')
            ->call('syncNow')
            ->assertSee('BJ-LIVEWIRE-1')
            ->assertSee('Tersinkron');

        // Backfill another paid order via CLI --sync
        $order2 = $this->createPaidOrder();
        $this->artisan('csa:sync-pending', ['--sync' => true])
            ->assertSuccessful();

        $this->assertDatabaseHas('csa_sync_records', [
            'order_id' => $order2->id,
            'status' => CsaSyncRecord::STATUS_SYNCED,
        ]);
    }

    private function createPaidOrder(
        int $unitPrice = 100_000,
        int $qty = 1,
        int $lineDiscount = 0,
        int $headerDiscount = 0,
        int $shippingCost = 10_000,
    ): Order {
        $customer = User::factory()->create([
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
        ]);

        $paymentMethod = PaymentMethod::query()->firstOrCreate(
            ['slug' => 'komerce-va-bca'],
            [
                'title' => 'BCA Virtual Account',
                'driver' => 'komerce',
                'is_enabled' => true,
            ],
        );

        $inventory = Inventory::query()->firstOrCreate(
            ['code' => 'oceanmall-cirebon'],
            [
                'name' => 'OceanMall Cirebon',
                'email' => 'wh@oceanmall.test',
                'street_address' => 'Jl. Tuparev 109F',
                'postal_code' => '45153',
                'city' => 'Cirebon',
                'is_default' => true,
            ],
        );

        $shippingAddress = OrderAddress::query()->create([
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
            'street_address' => 'Jl. Sudirman No. 1',
            'postal_code' => '10220',
            'city' => 'Jakarta Pusat',
            'state' => 'DKI Jakarta',
            'phone' => '08123456789',
            'country_name' => 'Indonesia',
        ]);

        $product = Product::query()->where('sku', 'SKU-RAPA-01')->first()
            ?? Product::factory()->standard()->create([
                'name' => 'RAPAtech Charger 30W',
                'sku' => 'SKU-RAPA-01',
                'published_at' => now()->subDay(),
            ]);

        $grandTotal = ($unitPrice * $qty - $lineDiscount) - $headerDiscount + $shippingCost;

        $order = Order::factory()->create([
            'number' => 'ORD-CSA-'.uniqid(),
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'shipping_address_id' => $shippingAddress->id,
            'price_amount' => $grandTotal,
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => now(),
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_type' => $product->getMorphClass(),
            'name' => $product->name,
            'sku' => $product->sku,
            'quantity' => $qty,
            'unit_price_amount' => $unitPrice,
            'discount_amount' => $lineDiscount,
        ]);

        OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $inventory->id,
            'carrier_code' => 'jne',
            'carrier_name' => 'JNE',
            'service_code' => 'REG',
            'service_name' => 'REG',
            'cost' => $shippingCost,
            'currency_code' => 'IDR',
            'status' => 'pending',
            'driver' => 'rajaongkir',
        ]);

        $order->refresh();

        return $order;
    }

    /**
     * When two orders shared a number before the 2026_12_17_000100 migration
     * and the higher-id order already owns the CSA sale sync record (e.g.
     * timed out on its first attempt), the migration keeps the shared number
     * on the CSA owner and renumbers the other order so retries stay idempotent
     * and the other order can sync under its own number. Retries also always
     * post the persisted pos_reference rather than a mutated order number.
     */
    public function test_order_number_upgrade_preserves_higher_id_csa_owner_and_retries_reuse_persisted_pos_reference(): void
    {
        $migration = require database_path('migrations/2026_12_17_000100_enforce_unique_order_number.php');
        $shared = 'ORD-CSA-SHARED';
        $ids = [];

        try {
            $migration->down();

            $order1 = $this->createPaidOrder(unitPrice: 100_000, qty: 1, lineDiscount: 0, headerDiscount: 0, shippingCost: 15_000);
            $order2 = $this->createPaidOrder(unitPrice: 100_000, qty: 1, lineDiscount: 0, headerDiscount: 0, shippingCost: 15_000);
            $ids = [$order1->id, $order2->id];
            $order1->forceFill(['number' => $shared])->save();
            $order2->forceFill(['number' => $shared])->save();

            // Higher-id order reaches CSA first and times out (504).
            $shouldTimeout = true;
            $postedRefs = [];
            Http::fake([
                'https://csa-core.example.invalid/api/bjual_x' => function (Request $request) use (&$shouldTimeout, &$postedRefs) {
                    if ($shouldTimeout) {
                        return Http::response(['error' => 'Gateway Timeout'], 504);
                    }

                    $body = $request->data();
                    $postedRefs[] = ($body['action'] ?? '').':'.($body['bjualHeaderInfo']['ctrxnum_pos'] ?? '');

                    return Http::response([
                        'result' => true,
                        'onsuccess' => [
                            'csiteid' => 'PUSAT',
                            'ccusid' => 'CUST-OM',
                            'ccusnam' => 'OCEANMALL ONLINE',
                            'cwhseid' => 'GDG01',
                            'cconum' => 'BJ-202612-'.count($postedRefs),
                        ],
                    ], 200);
                },
            ]);

            try {
                resolve(SyncOrderToCsa::class)->handle($order2->fresh());
                $this->fail('Expected timeout CsaApiException on first attempt.');
            } catch (CsaApiException) {
            }

            $record2 = CsaSyncRecord::query()->where('order_id', $order2->id)->where('document_kind', CsaSyncRecord::KIND_SALE)->sole();
            $this->assertSame($shared, $record2->pos_reference);
            $this->assertSame(CsaSyncRecord::STATUS_FAILED, $record2->status);

            // Migration preserves the shared number on the CSA owner ($order2) and renumbers $order1.
            $migration->up();

            $this->assertSame($shared, $order2->fresh()->number);
            $this->assertSame($shared.'-'.$order1->id, $order1->fresh()->number);
            $this->assertSame($shared, $order1->fresh()->renumbered_from);

            $shouldTimeout = false;

            // Retry for $order2 posts the same original pos_reference, then $order1 syncs cleanly under its new number.
            $synced2 = resolve(SyncOrderToCsa::class)->handle($order2->fresh());
            $synced1 = resolve(SyncOrderToCsa::class)->handle($order1->fresh());
            $cancelled2 = resolve(CancelOrderInCsa::class)->handle($order2->fresh());

            $this->assertSame(CsaSyncRecord::STATUS_SYNCED, $synced2->status);
            $this->assertSame($shared, $synced2->pos_reference);
            $this->assertSame(CsaSyncRecord::STATUS_SYNCED, $synced1->status);
            $this->assertSame($shared.'-'.$order1->id, $synced1->pos_reference);
            $this->assertSame(CsaSyncRecord::STATUS_CANCELLED, $cancelled2->status);
            $this->assertSame([
                'add:'.$shared,
                'add:'.$shared.'-'.$order1->id,
                'cancel:'.$shared,
            ], $postedRefs);

            // Defense-in-depth: even if an order's number changes after a failed attempt,
            // retrying SyncOrderToCsa still posts the persisted pos_reference.
            $order3 = $this->createPaidOrder(unitPrice: 100_000, qty: 1, lineDiscount: 0, headerDiscount: 0, shippingCost: 15_000);
            $ids[] = $order3->id;
            $order3->forceFill(['number' => 'ORD-CSA-RENAMED-ORIG'])->save();
            CsaSyncRecord::query()->create([
                'order_id' => $order3->id,
                'api_type' => CsaSyncRecord::API_BJUAL,
                'document_kind' => CsaSyncRecord::KIND_SALE,
                'pos_reference' => 'ORD-CSA-RENAMED-ORIG',
                'status' => CsaSyncRecord::STATUS_FAILED,
            ]);
            $order3->forceFill(['number' => 'ORD-CSA-RENAMED-NEW'])->save();

            $synced3 = resolve(SyncOrderToCsa::class)->handle($order3->fresh());
            $this->assertSame(CsaSyncRecord::STATUS_SYNCED, $synced3->status);
            $this->assertSame('ORD-CSA-RENAMED-ORIG', $synced3->pos_reference);
            $this->assertSame('add:ORD-CSA-RENAMED-ORIG', end($postedRefs));
        } finally {
            if ($ids !== []) {
                DB::table('csa_sync_records')->whereIn('order_id', $ids)->delete();
                DB::table('order_shipments')->whereIn('order_id', $ids)->delete();
                DB::table(shopper_table('order_items'))->whereIn('order_id', $ids)->delete();
                DB::table(shopper_table('orders'))->whereIn('id', $ids)->delete();
            }
        }
    }

    public function test_a_partly_refunded_sale_still_names_its_payment(): void
    {
        Http::preventStrayRequests();
        config(['csa.trigger' => 'on_completed', 'csa.api_type' => 'bso_x']);
        resolve(CsaSettings::class)->flush();
        Queue::fake([SyncOrderToCsaJob::class]);
        $order = $this->createPaidOrder();
        $order->forceFill(['shipping_status' => 'unfulfilled'])->save();
        OrderShipment::sole()->forceFill(['status' => 'in_transit', 'awb' => '12345'])->save();
        resolve(RecordOrderRefund::class)->handle($order, 5000, 'Ongkir', User::factory()->create(), reference: 'REF-123');
        resolve(ConfirmOrderReceived::class)->handle($order->refresh());
        $this->assertSame(OrderStatus::Completed, $order->refresh()->status);
        Queue::assertPushed(SyncOrderToCsaJob::class);
        Http::fake(['https://csa-core.example.invalid/api/bso_x' => Http::response(['result' => true, 'onsuccess' => ['csonum' => 'FAKE1']])]);
        (new SyncOrderToCsaJob($order->id))->handle(resolve(SyncOrderToCsa::class));
        $this->assertSame(CsaSyncRecord::STATUS_SYNCED, CsaSyncRecord::sole()->status);
        $this->assertArrayHasKey('paymentInfo', CsaSyncRecord::sole()->request_payload);
    }

    public function test_an_archived_cancellation_is_not_backfilled_as_a_sale(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://csa-core.example.invalid/api/bjual_x' => Http::response(['result' => true, 'onsuccess' => ['cconum' => 'BJ-ERR']])]);
        $order = $this->createPaidOrder();
        resolve(RecordOrderRefund::class)->handle($order, 5000, 'partial', User::factory()->create(), reference: 'REF-123');
        $order->refresh()->forceFill(['status' => OrderStatus::Archived, 'cancelled_at' => now()])->save();
        $this->assertSame(105000, OrderRefunds::owed($order));
        $this->artisan('csa:sync-pending', ['--sync' => true])->assertSuccessful();
        $this->assertSame([], CsaSyncRecord::where('order_id', $order->id)->pluck('status')->all());
        Http::assertNothingSent();
    }

    public function test_an_archived_cancellation_is_not_a_best_seller(): void
    {
        Http::preventStrayRequests();
        $order = $this->createPaidOrder();
        resolve(RecordOrderRefund::class)->handle($order, 5000, 'partial', User::factory()->create(), reference: 'REF-123');
        $order->refresh()->forceFill(['status' => OrderStatus::Archived, 'cancelled_at' => now()])->save();
        $this->assertSame(105000, OrderRefunds::owed($order));
        $this->configureShopperCpanel();
        $admin = User::factory()->create()->assignRole(config('shopper.admin.roles.admin'));
        $rows = Livewire::actingAs($admin)->test(TopSellingProducts::class)->viewData('items');
        $this->assertSame([], $rows->pluck('total_sales', 'sku')->all());
    }
}
