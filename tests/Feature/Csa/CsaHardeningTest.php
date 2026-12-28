<?php

declare(strict_types=1);

namespace Tests\Feature\Csa;

use App\Integrations\Csa\Actions\CancelOrderInCsa;
use App\Integrations\Csa\Actions\ReconcileCsaRecord;
use App\Integrations\Csa\Actions\SyncOrderToCsa;
use App\Integrations\Csa\Actions\SyncReturnToCsa;
use App\Integrations\Csa\Exceptions\CsaApiException;
use App\Integrations\Csa\Jobs\CancelOrderInCsaJob;
use App\Integrations\Csa\Jobs\SyncOrderToCsaJob;
use App\Integrations\Csa\Livewire\CsaIntegrationPage;
use App\Integrations\Csa\Livewire\CsaOrderSync;
use App\Integrations\Csa\Models\CsaSyncRecord;
use App\Integrations\Csa\Support\CsaPayloadBuilder;
use App\Integrations\Csa\Support\CsaSettings;
use App\Models\OrderReturnRequest;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Livewire\Livewire;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Events\Orders\OrderCreated;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderAddress;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\PaymentMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class CsaHardeningTest extends TestCase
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
        config()->set('csa.default_uom', 'PCS');
        config()->set('csa.include_shipping', true);
        config()->set('csa.require_reason_code', true);
        config()->set('csa.shipping_reason_code', 'R-ONGKIR');
        config()->set('csa.other_fee_reason_code', 'R-LAIN');
        config()->set('csa.bank_map', ['komerce-va-bca' => 'BBCA1']);
        config()->set('csa.warehouse_map', ['wh-cirebon' => 'GDG-CRB', 'wh-jakarta' => 'GDG-JKT']);

        resolve(CsaSettings::class)->flush();
    }

    public function test_cancel_waits_for_lock_and_throws_retryable_instead_of_marking_processing_record_cancelled(): void
    {
        $order = $this->makeOrder();

        $record = CsaSyncRecord::query()->create([
            'order_id' => $order->id,
            'document_kind' => CsaSyncRecord::KIND_SALE,
            'api_type' => CsaSyncRecord::API_BJUAL,
            'pos_reference' => $order->number,
            'status' => CsaSyncRecord::STATUS_PROCESSING,
            'last_attempted_at' => now(),
        ]);

        // Hold the exact per-order lock as if SyncOrderToCsa has an HTTP call in flight.
        $heldLock = Cache::lock("csa.sync.order.{$order->id}", 60);
        $this->assertTrue($heldLock->get());

        try {
            // Use a quick lock wait check: block(5) will time out and throw retryable CsaApiException.
            try {
                resolve(CancelOrderInCsa::class)->handle($order);
                $this->fail('Expected retryable CsaApiException while sync lock is held');
            } catch (CsaApiException $e) {
                $this->assertTrue($e->retryable);
            }

            // Record MUST still be processing, NEVER prematurely marked cancelled locally!
            $record->refresh();
            $this->assertSame(CsaSyncRecord::STATUS_PROCESSING, $record->status);
        } finally {
            $heldLock->release();
        }
    }

    public function test_sync_queues_cancel_immediately_if_order_was_cancelled_while_http_add_was_in_flight(): void
    {
        Queue::fake();
        $order = $this->makeOrder();

        Http::fake([
            'https://csa-core.example.invalid/api/bjual_x' => function () use ($order) {
                // Simulate staff cancelling the order in DB while CSA HTTP POST is in flight.
                Order::query()->whereKey($order->id)->update(['status' => OrderStatus::Cancelled->value]);

                return Http::response([
                    'result' => true,
                    'onsuccess' => [
                        'csiteid' => 'PUSAT',
                        'ccusid' => 'CUST-OM',
                        'ccusnam' => 'OCEANMALL',
                        'cwhseid' => 'GDG-CRB',
                        'cconum' => 'BJ-RACE-001',
                    ],
                ], 200);
            },
        ]);

        $record = resolve(SyncOrderToCsa::class)->handle($order);

        $this->assertSame(CsaSyncRecord::STATUS_SYNCED, $record->status);
        $this->assertSame('BJ-RACE-001', $record->csa_document_number);
        Queue::assertPushed(CancelOrderInCsaJob::class, fn (CancelOrderInCsaJob $job): bool => $job->orderId === $order->id);
    }

    public function test_stale_processing_record_is_recoverable_via_can_push_and_sync_pending_command(): void
    {
        $staleOrder = $this->makeOrder();
        $freshOrder = $this->makeOrder();

        $staleRecord = CsaSyncRecord::query()->create([
            'order_id' => $staleOrder->id,
            'document_kind' => CsaSyncRecord::KIND_SALE,
            'api_type' => CsaSyncRecord::API_BJUAL,
            'pos_reference' => $staleOrder->number,
            'status' => CsaSyncRecord::STATUS_PROCESSING,
            'last_attempted_at' => now()->subMinutes(5),
        ]);

        $freshRecord = CsaSyncRecord::query()->create([
            'order_id' => $freshOrder->id,
            'document_kind' => CsaSyncRecord::KIND_SALE,
            'api_type' => CsaSyncRecord::API_BJUAL,
            'pos_reference' => $freshOrder->number,
            'status' => CsaSyncRecord::STATUS_PROCESSING,
            'last_attempted_at' => now()->subSeconds(10),
        ]);

        $this->assertTrue($staleRecord->isStaleProcessing());
        $this->assertTrue($staleRecord->canPush());
        $this->assertFalse($freshRecord->isStaleProcessing());
        $this->assertFalse($freshRecord->canPush());

        Http::fake([
            'https://csa-core.example.invalid/api/bjual_x' => Http::response([
                'result' => true,
                'onsuccess' => [
                    'csiteid' => 'PUSAT',
                    'ccusid' => 'CUST-OM',
                    'ccusnam' => 'OCEANMALL',
                    'cwhseid' => 'GDG-CRB',
                    'cconum' => 'BJ-RECOVERED-1',
                ],
            ], 200),
        ]);

        $this->artisan('csa:sync-pending', ['--sync' => true])
            ->assertSuccessful();

        $this->assertSame(CsaSyncRecord::STATUS_SYNCED, $staleRecord->fresh()->status);
        $this->assertSame('BJ-RECOVERED-1', $staleRecord->fresh()->csa_document_number);
        $this->assertSame(CsaSyncRecord::STATUS_PROCESSING, $freshRecord->fresh()->status);
    }

    public function test_empty_document_number_on_result_true_fails_safely_instead_of_wedging_record(): void
    {
        $order = $this->makeOrder();

        Http::fake([
            'https://csa-core.example.invalid/api/bjual_x' => Http::response([
                'result' => true,
                'onsuccess' => [
                    'csiteid' => 'PUSAT',
                    'ccusid' => 'CUST-OM',
                    'cconum' => '',
                ],
            ], 200),
        ]);

        try {
            resolve(SyncOrderToCsa::class)->handle($order);
            $this->fail('Expected CsaApiException when cconum is blank');
        } catch (CsaApiException $e) {
            $this->assertFalse($e->retryable);
            $this->assertStringContainsString('cconum', $e->getMessage());
        }

        $record = CsaSyncRecord::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame(CsaSyncRecord::STATUS_FAILED, $record->status);
        $this->assertTrue($record->canPush());
        $this->assertTrue($record->canReconcile());
    }

    public function test_missing_shipping_reason_code_fails_fast_when_require_reason_code_is_enabled(): void
    {
        config()->set('csa.shipping_reason_code', '');
        config()->set('csa.require_reason_code', true);
        resolve(CsaSettings::class)->flush();

        $order = $this->makeOrder(shippingCost: 15_000);
        Http::fake();

        try {
            resolve(SyncOrderToCsa::class)->handle($order);
            $this->fail('Expected InvalidArgumentException when creason is missing for nadj > 0');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('creason', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_tax_exclusive_order_is_grossed_up_into_tax_inclusive_line_prices_without_polluting_nadj2(): void
    {
        // Pre-tax unit price 100,000 + exclusive PPN 11% (11,000) + shipping 15,000 = 126,000.
        $order = $this->makeOrder(
            unitPrice: 100_000,
            qty: 1,
            lineDiscount: 0,
            shippingCost: 15_000,
            taxAmount: 11_000,
            taxInclusive: false,
        );

        $payload = resolve(CsaPayloadBuilder::class)->buildBjualAdd($order);

        $line = $payload['lineItemsInfo'][0];
        $this->assertSame(111_000, $line['nhrgjua']);
        $this->assertArrayNotHasKey('nrpdisc', $line);
        $this->assertSame(15_000, $payload['bjualHeaderInfo']['nadj']);
        $this->assertArrayNotHasKey('nadj2', $payload['bjualHeaderInfo']);
        $this->assertSame(126_000, $payload['paymentInfo'][0]['namount']);
    }

    public function test_bso_x_uses_zero_ppn_for_untaxed_orders_and_omits_cuom_when_empty(): void
    {
        config()->set('csa.api_type', 'bso_x');
        config()->set('csa.ppn_percent', null);
        config()->set('csa.default_uom', '');
        resolve(CsaSettings::class)->flush();

        $order = $this->makeOrder(unitPrice: 100_000, qty: 1, shippingCost: 10_000, taxAmount: 0);

        $bso = resolve(CsaPayloadBuilder::class)->buildBsoAdd($order);

        $this->assertSame(0.0, $bso['soHeaderInfo']['npctppn']);
        $this->assertSame(100_000, $bso['soHeaderInfo']['namount']);
        $this->assertArrayNotHasKey('cuom', $bso['lineItemsInfo'][0]);

        // Meanwhile bjual_x MUST require non-empty cuom (spec page 5).
        $this->expectException(InvalidArgumentException::class);
        resolve(CsaPayloadBuilder::class)->buildBjualAdd($order);
    }

    /**
     * CSA confirmed `namount` is numeric: the quoted examples on spec pages 4 & 8
     * are not followed, and the retired CSA_PAYMENT_AMOUNT_AS_STRING switch of an
     * old .env must not turn the amounts back into strings.
     */
    public function test_payment_amounts_are_json_numbers_even_with_the_retired_string_switch(): void
    {
        config()->set('csa.payment_amount_as_string', true);
        resolve(CsaSettings::class)->flush();

        $order = $this->makeOrder(unitPrice: 100_000, qty: 1, shippingCost: 15_000);
        $builder = resolve(CsaPayloadBuilder::class);

        $bjual = $builder->buildBjualAdd($order);
        $this->assertSame(115_000, $bjual['paymentInfo'][0]['namount']);
        $this->assertSame(0, $bjual['paymentInfo'][0]['namtchg']);

        $json = (string) json_encode($bjual);
        $this->assertStringContainsString('"namount":115000', $json);
        $this->assertStringContainsString('"namtchg":0', $json);

        // The order is paid, so bso_x carries paymentInfo too.
        $bso = $builder->buildBsoAdd($order);
        $this->assertSame(115_000, $bso['paymentInfo'][0]['namount']);
        $this->assertIsInt($bso['soHeaderInfo']['namount']);
    }

    public function test_manual_reconciliation_recovers_duplicate_after_timeout_and_enables_cancel(): void
    {
        $order = $this->makeOrder();

        Http::fake([
            'https://csa-core.example.invalid/api/bjual_x' => Http::sequence()
                ->push([
                    'result' => false,
                    'onfail' => ['cerror' => 'ctrxnum_pos sudah pernah tercatat sebelumnya di CSA'],
                ], 200)
                ->push([
                    'result' => true,
                    'onsuccess' => [
                        'csiteid' => 'PUSAT',
                        'ccusid' => 'CUST-OM',
                        'ccusnam' => 'OCEANMALL',
                        'cconum' => 'BJ-TIMEOUT-77',
                    ],
                ], 200),
        ]);

        try {
            resolve(SyncOrderToCsa::class)->handle($order);
            $this->fail('Expected duplicate reference CsaApiException');
        } catch (CsaApiException $e) {
            $this->assertTrue($e->isDuplicateReference());
            $this->assertFalse($e->retryable);
        }

        $record = CsaSyncRecord::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertTrue($record->canReconcile());

        $reconciled = resolve(ReconcileCsaRecord::class)->handle(
            record: $record,
            csaCustomerId: 'CUST-OM',
            csaDocumentNumber: 'BJ-TIMEOUT-77',
            csaSiteId: 'PUSAT',
            csaWarehouseId: 'GDG-CRB',
        );

        $this->assertSame(CsaSyncRecord::STATUS_SYNCED, $reconciled->status);
        $this->assertTrue($reconciled->isSynced());
        $this->assertTrue($reconciled->canCancel());

        $cancelled = resolve(CancelOrderInCsa::class)->handle($order);
        $this->assertSame(CsaSyncRecord::STATUS_CANCELLED, $cancelled?->status);

        // Also test cPanel Livewire reconcileManual action on a second failed record.
        $adminRole = Role::query()->firstOrCreate([
            'name' => config('shopper.admin.roles.admin', 'administrator'),
            'guard_name' => 'web',
        ]);
        $admin = User::factory()->create();
        $admin->assignRole($adminRole);

        $order2 = $this->makeOrder();
        $failed2 = CsaSyncRecord::query()->create([
            'order_id' => $order2->id,
            'document_kind' => CsaSyncRecord::KIND_SALE,
            'api_type' => CsaSyncRecord::API_BJUAL,
            'pos_reference' => $order2->number,
            'status' => CsaSyncRecord::STATUS_FAILED,
            'last_error' => 'sudah pernah tercatat',
        ]);

        Livewire::actingAs($admin)
            ->test(CsaIntegrationPage::class)
            ->callTableAction('reconcileManual', $failed2, data: [
                'csa_customer_id' => 'CUST-OM',
                'csa_document_number' => 'BJ-MANUAL-88',
                'csa_site_id' => 'PUSAT',
                'csa_warehouse_id' => 'GDG-CRB',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame('BJ-MANUAL-88', $failed2->fresh()->csa_document_number);
        $this->assertSame(CsaSyncRecord::STATUS_SYNCED, $failed2->fresh()->status);
    }

    public function test_return_sync_posts_negative_nqjual_with_exact_crosscheck_and_supports_cancel(): void
    {
        // Order with 2 qty @ Rp100,000 - Rp20,000 line discount => net Rp90,000/unit.
        $order = $this->makeOrder(unitPrice: 100_000, qty: 2, lineDiscount: 20_000, shippingCost: 15_000);
        $orderItem = $order->items()->firstOrFail();

        $rma = OrderReturnRequest::query()->create([
            'order_id' => $order->id,
            'user_id' => $order->customer_id,
            'status' => OrderReturnRequest::STATUS_APPROVED,
            'reason' => 'damaged',
            'description' => 'Unit cacat saat diterima',
            'items' => [['order_item_id' => $orderItem->id, 'qty' => 1]],
        ]);

        $captured = [];
        Http::fake([
            'https://csa-core.example.invalid/api/bjual_x' => function (Request $request) use (&$captured) {
                $captured[] = $request->data();

                return Http::response([
                    'result' => true,
                    'onsuccess' => [
                        'csiteid' => 'PUSAT',
                        'ccusid' => 'CUST-OM',
                        'ccusnam' => 'OCEANMALL',
                        'cwhseid' => 'GDG-CRB',
                        'cconum' => 'RJ-202612-0001',
                    ],
                ], 200);
            },
        ]);

        $returnRecord = resolve(SyncReturnToCsa::class)->handle($rma);

        $this->assertSame('rma-'.$rma->id, $returnRecord->document_kind);
        $this->assertTrue($returnRecord->isReturn());
        $this->assertSame($order->number.'-RMA-'.$rma->id, $returnRecord->pos_reference);
        $this->assertSame('RJ-202612-0001', $returnRecord->csa_document_number);

        $addReq = $captured[0];
        $this->assertSame('add', $addReq['action']);
        $this->assertSame(-1, $addReq['lineItemsInfo'][0]['nqjual']);
        $this->assertSame(90_000, $addReq['lineItemsInfo'][0]['nhrgjua']);
        $this->assertSame(-90_000, $addReq['paymentInfo'][0]['namount']);

        // Idempotent: second call sends nothing.
        resolve(SyncReturnToCsa::class)->handle($rma);
        $this->assertCount(1, $captured);

        // Return document can also be cancelled via CancelOrderInCsa($order, $returnRecord).
        $cancelled = resolve(CancelOrderInCsa::class)->handle($order, $returnRecord);
        $this->assertSame(CsaSyncRecord::STATUS_CANCELLED, $cancelled?->status);
        $this->assertSame('cancel', $captured[1]['action']);
        $this->assertSame('RJ-202612-0001', $captured[1]['bjualHeaderInfo']['cconum']);
    }

    public function test_on_created_trigger_dispatches_for_bso_x_unpaid_cod_only_and_warns_on_split_warehouses(): void
    {
        Queue::fake();
        config()->set('csa.api_type', 'bso_x');
        config()->set('csa.trigger', 'on_created');
        resolve(CsaSettings::class)->flush();

        $codOrder = $this->makeOrder(paymentStatus: PaymentStatus::Pending, addSecondWarehouse: true);

        event(new OrderCreated($codOrder));
        Queue::assertPushed(SyncOrderToCsaJob::class, 1);

        $payload = resolve(CsaPayloadBuilder::class)->buildBsoAdd($codOrder);
        $this->assertArrayNotHasKey('paymentInfo', $payload);
        $this->assertStringContainsString('Split WH:', $payload['soHeaderInfo']['csofoot3']);

        // Switching to bjual_x must NOT dispatch on OrderCreated.
        Queue::fake();
        config()->set('csa.api_type', 'bjual_x');
        resolve(CsaSettings::class)->flush();

        event(new OrderCreated($codOrder));
        Queue::assertNotPushed(SyncOrderToCsaJob::class);

        // Multi-warehouse warning appears in CsaOrderSync card.
        $adminRole = Role::query()->firstOrCreate([
            'name' => config('shopper.admin.roles.admin', 'administrator'),
            'guard_name' => 'web',
        ]);
        $admin = User::factory()->create();
        $admin->assignRole($adminRole);

        Livewire::actingAs($admin)
            ->test(CsaOrderSync::class, ['order' => $codOrder])
            ->assertSee('Pesanan Split Multi-Gudang')
            ->assertSee('GDG-CRB')
            ->assertSee('GDG-JKT');
    }

    private function makeOrder(
        int $unitPrice = 100_000,
        int $qty = 1,
        int $lineDiscount = 0,
        int $shippingCost = 10_000,
        int $taxAmount = 0,
        bool $taxInclusive = true,
        PaymentStatus $paymentStatus = PaymentStatus::Paid,
        bool $addSecondWarehouse = false,
    ): Order {
        $customer = User::factory()->create(['first_name' => 'Andi', 'last_name' => 'Wijaya']);

        $paymentMethod = PaymentMethod::query()->firstOrCreate(
            ['slug' => 'komerce-va-bca'],
            ['title' => 'BCA Virtual Account', 'driver' => 'komerce', 'is_enabled' => true],
        );

        $inv1 = Inventory::query()->firstOrCreate(
            ['code' => 'wh-cirebon'],
            [
                'name' => 'OceanMall Cirebon',
                'email' => 'crb@oceanmall.test',
                'street_address' => 'Jl. Tuparev 109F',
                'postal_code' => '45153',
                'city' => 'Cirebon',
                'is_default' => true,
            ],
        );

        $shippingAddress = OrderAddress::query()->create([
            'first_name' => 'Andi',
            'last_name' => 'Wijaya',
            'street_address' => 'Jl. Sudirman No. 1',
            'postal_code' => '10220',
            'city' => 'Jakarta Pusat',
            'state' => 'DKI Jakarta',
            'phone' => '08123456789',
            'country_name' => 'Indonesia',
        ]);

        $product = Product::query()->where('sku', 'SKU-CSA-HARD-01')->first()
            ?? Product::factory()->standard()->create([
                'name' => 'RAPAtech Cable 240W',
                'sku' => 'SKU-CSA-HARD-01',
                'published_at' => now()->subDay(),
            ]);

        $itemsNet = ($unitPrice * $qty) - $lineDiscount;
        $grandTotal = $itemsNet + ($taxInclusive ? 0 : $taxAmount) + $shippingCost;

        $order = Order::factory()->create([
            'number' => 'ORD-CSAH-'.strtoupper(substr(md5(uniqid('', true)), 0, 8)),
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'shipping_address_id' => $shippingAddress->id,
            'price_amount' => $grandTotal,
            'tax_amount' => $taxAmount,
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => $paymentStatus,
            'paid_at' => $paymentStatus === PaymentStatus::Paid ? now() : null,
            'metadata' => json_encode([
                'checkout_totals' => [
                    'shipping' => $shippingCost,
                    'tax_inclusive' => $taxInclusive,
                ],
            ], JSON_THROW_ON_ERROR),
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
            'tax_amount' => $taxAmount,
        ]);

        OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $inv1->id,
            'carrier_code' => 'jne',
            'carrier_name' => 'JNE',
            'service_code' => 'REG',
            'service_name' => 'REG',
            'cost' => $shippingCost,
            'currency_code' => 'IDR',
            'status' => 'pending',
            'driver' => 'rajaongkir',
        ]);

        if ($addSecondWarehouse) {
            $inv2 = Inventory::query()->firstOrCreate(
                ['code' => 'wh-jakarta'],
                [
                    'name' => 'OceanMall Jakarta',
                    'email' => 'jkt@oceanmall.test',
                    'street_address' => 'Jl. Sudirman 10',
                    'postal_code' => '12190',
                    'city' => 'Jakarta Selatan',
                    'is_default' => false,
                ],
            );

            OrderShipment::query()->create([
                'order_id' => $order->id,
                'inventory_id' => $inv2->id,
                'carrier_code' => 'jne',
                'carrier_name' => 'JNE',
                'service_code' => 'REG',
                'service_name' => 'REG',
                'cost' => 0,
                'currency_code' => 'IDR',
                'status' => 'pending',
                'driver' => 'rajaongkir',
            ]);
        }

        return $order->refresh();
    }
}
