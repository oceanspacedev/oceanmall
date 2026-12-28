<?php

declare(strict_types=1);

namespace Tests\Feature\QaRegression;

use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\Shipping\MirrorManualShopperShipping;
use App\Actions\Shipping\ReshipOrderShipment;
use App\Actions\Warehouse\OverrideAllocation;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\OrderShipping;
use Shopper\Core\Models\OrderTaxLine;
use Shopper\Core\Models\TaxZone;
use Shopper\Core\Models\Zone;
use Shopper\Payment\Enum\TransactionStatus;
use Shopper\Payment\Enum\TransactionType;
use Shopper\Payment\Models\PaymentTransaction;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * scripts/qa/reconcile.php checks an order's total against the tax mode its
 * stored tax lines prove: inside the prices, or added on top. When they
 * prove none (both formulas give the same amount, or there are no lines),
 * the order is AMBIGUOUS, neither passed nor flagged, unless its price
 * matches neither total. The script runs as itself, on a database file of
 * its own.
 */
final class ReconcileOrderTotalTest extends TestCase
{
    private string $database;

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = storage_path('framework/testing/reconcile-'.bin2hex(random_bytes(6)).'.sqlite');
        File::ensureDirectoryExists(dirname($this->database));
        File::put($this->database, '');
        // SQLite on every run, PostgreSQL ones included: the script reads this file.
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', $this->database);
        DB::purge('sqlite');
        $this->artisan('migrate')->assertSuccessful();
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        File::delete($this->database);

        parent::tearDown();
    }

    public function test_an_order_whose_tax_mode_the_lines_do_not_prove_is_ambiguous(): void
    {
        // 0.1% of Rp10.000 is Rp10 inside the price and Rp10 added: the line cannot tell.
        $this->order('ORD-COINCIDE-ADDED', price: 19010, unit: 10000, rate: 0.1, lineTax: 10, shipping: 9000);
        $this->order('ORD-COINCIDE-INSIDE', price: 19000, unit: 10000, rate: 0.1, lineTax: 10, shipping: 9000);
        $this->order('ORD-COINCIDE-NEITHER', price: 19005, unit: 10000, rate: 0.1, lineTax: 10, shipping: 9000);
        $this->order('ORD-TAX-WITHOUT-LINES', price: 116000, unit: 100000, rate: null, lineTax: 5000, shipping: 11000);
        // 11% of Rp111.000: Rp11.000 inside the price, Rp12.210 added. The line proves the mode.
        $this->order('ORD-INSIDE-CHARGED-TWICE', price: 133000, unit: 111000, rate: 11, lineTax: 11000, shipping: 11000);
        $this->order('ORD-INSIDE', price: 122000, unit: 111000, rate: 11, lineTax: 11000, shipping: 11000);
        $this->order('ORD-ADDED', price: 134210, unit: 111000, rate: 11, lineTax: 12210, shipping: 11000);
        $this->order('ORD-UNTAXED', price: 122000, unit: 111000, rate: null, lineTax: 0, shipping: 11000);

        [$exit, $lines] = $this->reconcile();

        $this->assertSame(['ORD-COINCIDE-NEITHER', 'ORD-INSIDE-CHARGED-TWICE'], $this->ordersIn($lines, 'ORDER_TOTAL'), implode("\n", $lines));
        $this->assertSame(['ORD-COINCIDE-ADDED', 'ORD-COINCIDE-INSIDE', 'ORD-TAX-WITHOUT-LINES'], $this->ordersIn($lines, 'AMBIGUOUS'), implode("\n", $lines));
        $this->assertSame(1, $exit);
    }

    public function test_tax_lines_prove_no_mode_while_a_province_has_its_own_tax_zone(): void
    {
        $this->order('ORD-ADDED', price: 134210, unit: 111000, rate: 11, lineTax: 12210, shipping: 11000);
        $this->assertSame([0, []], $this->reconcile());

        TaxZone::query()->create([
            'country_id' => Country::factory()->create()->id,
            'province_code' => 'JK',
            'is_tax_inclusive' => false,
        ]);

        [$exit, $lines] = $this->reconcile();

        $this->assertSame(['ORD-ADDED'], $this->ordersIn($lines, 'AMBIGUOUS'), implode("\n", $lines));
        $this->assertSame(2, $exit);
    }

    /**
     * Shopper stores the tax of the country's zone; checkout charged the
     * province's when the address had one. Rp100.000 with 10% added by the
     * country and 5% added by the province: checkout charged Rp105.000 and the
     * order stores a tax of Rp10.000. Only a price below the untaxed sum is
     * still provably wrong, because a tax is never negative.
     */
    public function test_the_stored_tax_is_not_the_charged_one_while_a_province_has_its_own_tax_zone(): void
    {
        TaxZone::query()->create([
            'country_id' => Country::factory()->create()->id,
            'province_code' => 'JK',
            'is_tax_inclusive' => false,
        ]);
        $this->order('ORD-PROVINCE-ADDED', price: 105000, unit: 100000, rate: 10, lineTax: 10000, shipping: 0);
        $this->order('ORD-PROVINCE-ONLY', price: 105000, unit: 100000, rate: null, lineTax: 0, shipping: 0);
        $this->order('ORD-BELOW-ITEMS', price: 99000, unit: 100000, rate: 10, lineTax: 10000, shipping: 0);

        [$exit, $lines] = $this->reconcile();

        $this->assertSame(['ORD-BELOW-ITEMS'], $this->ordersIn($lines, 'ORDER_TOTAL'), implode("\n", $lines));
        $this->assertSame(['ORD-PROVINCE-ADDED', 'ORD-PROVINCE-ONLY'], $this->ordersIn($lines, 'AMBIGUOUS'), implode("\n", $lines));
        $this->assertSame(1, $exit);
    }

    /**
     * Checkout records whether the PPN sat inside the prices and stores the
     * tax it charged, province zone included (CreateOrder::storeCheckoutTotals()):
     * the total is checked against that mode, also while a province has its
     * own tax zone. Rp111.000 less a Rp11.100 coupon, 11% PPN: Rp9.900 inside
     * the price, Rp10.989 added. No tax line here proves a mode.
     */
    public function test_the_tax_mode_checkout_recorded_decides_the_total(): void
    {
        TaxZone::query()->create([
            'country_id' => Country::factory()->create()->id,
            'province_code' => 'JK',
            'is_tax_inclusive' => false,
        ]);
        $this->order('ORD-RECORDED-INSIDE', price: 110900, unit: 111000, rate: null, lineTax: 9900, shipping: 11000, discount: 11100, taxInclusive: true);
        $this->order('ORD-RECORDED-ADDED', price: 121889, unit: 111000, rate: null, lineTax: 10989, shipping: 11000, discount: 11100, taxInclusive: false);
        $this->order('ORD-RECORDED-INSIDE-CHARGED-TWICE', price: 120800, unit: 111000, rate: null, lineTax: 9900, shipping: 11000, discount: 11100, taxInclusive: true);
        $this->order('ORD-RECORDED-ADDED-NOT-CHARGED', price: 110900, unit: 111000, rate: null, lineTax: 10989, shipping: 11000, discount: 11100, taxInclusive: false);
        $this->order('ORD-RECORDED-UNTAXED', price: 110900, unit: 111000, rate: null, lineTax: 0, shipping: 11000, discount: 11100, taxInclusive: false);

        [$exit, $lines] = $this->reconcile();

        $this->assertSame(['ORD-RECORDED-ADDED-NOT-CHARGED', 'ORD-RECORDED-INSIDE-CHARGED-TWICE'], $this->ordersIn($lines, 'ORDER_TOTAL'), implode("\n", $lines));
        $this->assertSame([], $this->ordersIn($lines, 'AMBIGUOUS'), implode("\n", $lines));
        $this->assertSame(1, $exit);
    }

    /**
     * An order placed before checkout recorded its mode: checkout taxed each
     * line net of its coupon, so the line's PPN proves the mode on that net
     * price. Rp111.000 less Rp11.100, 11%: Rp9.900 inside, Rp10.989 added.
     */
    public function test_a_coupon_line_proves_its_tax_mode_on_the_price_after_the_coupon(): void
    {
        $this->order('ORD-COUPON-INSIDE', price: 110900, unit: 111000, rate: 11, lineTax: 9900, shipping: 11000, discount: 11100);
        $this->order('ORD-COUPON-ADDED', price: 121889, unit: 111000, rate: 11, lineTax: 10989, shipping: 11000, discount: 11100);
        $this->order('ORD-COUPON-INSIDE-CHARGED-TWICE', price: 120800, unit: 111000, rate: 11, lineTax: 9900, shipping: 11000, discount: 11100);

        [$exit, $lines] = $this->reconcile();

        $this->assertSame(['ORD-COUPON-INSIDE-CHARGED-TWICE'], $this->ordersIn($lines, 'ORDER_TOTAL'), implode("\n", $lines));
        $this->assertSame([], $this->ordersIn($lines, 'AMBIGUOUS'), implode("\n", $lines));
        $this->assertSame(1, $exit);
    }

    /**
     * 1% of Rp9.949 is Rp99 both added and inside the price; of the Rp9.948
     * left after a Rp1 coupon it is Rp99 added and Rp98 inside. A line of
     * Rp99 may be either: the full price proves no mode, so the line proves
     * none, and neither total is flagged.
     */
    public function test_a_line_whose_price_before_the_coupon_fits_both_formulas_proves_no_mode(): void
    {
        $this->order('ORD-ROUNDING-INSIDE', price: 9948, unit: 9949, rate: 1, lineTax: 99, shipping: 0, discount: 1);
        $this->order('ORD-ROUNDING-ADDED', price: 10047, unit: 9949, rate: 1, lineTax: 99, shipping: 0, discount: 1);

        [$exit, $lines] = $this->reconcile();

        $this->assertSame([], $this->ordersIn($lines, 'ORDER_TOTAL'), implode("\n", $lines));
        $this->assertSame(['ORD-ROUNDING-ADDED', 'ORD-ROUNDING-INSIDE'], $this->ordersIn($lines, 'AMBIGUOUS'), implode("\n", $lines));
        $this->assertSame(2, $exit);
    }

    /**
     * Staff moved a paid order's line to another warehouse, whose parcel
     * costs Rp18.000 instead of the Rp10.000 checkout charged:
     * OverrideAllocation keeps the price and records the difference. The
     * price still holds Rp99.900 of goods (11% PPN inside) and the Rp10.000.
     */
    public function test_a_paid_order_keeps_the_freight_it_was_charged_when_its_parcels_are_re_costed(): void
    {
        $from = Inventory::factory()->create(['is_default' => true]);
        $to = Inventory::factory()->create(['is_default' => false]);
        $product = Product::factory()->standard()->create();
        $product->mutateStock($from->id, 3);
        $product->mutateStock($to->id, 5);
        $order = Order::factory()->create([
            'number' => 'ORD-RECOSTED',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => now(),
            'invoice_number' => 'INV-RECOSTED',
            'price_amount' => 109900,
            'tax_amount' => 9900,
            'currency_code' => 'IDR',
            'metadata' => json_encode(['checkout_totals' => ['shipping' => 10000, 'tax_inclusive' => true]]),
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'quantity' => 1, 'unit_price_amount' => 99900, 'discount_amount' => 0, 'tax_amount' => 9900]);
        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'driver' => 'manual',
            'type' => TransactionType::Capture,
            'status' => TransactionStatus::Success,
            'amount' => 109900,
            'currency_code' => 'IDR',
            'reference' => 'CAPTURE-RECOSTED',
        ]);
        $shipment = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $from->id,
            'carrier_code' => 'jne',
            'service_code' => 'REG',
            'cost' => 10000,
            'currency_code' => 'IDR',
            'status' => 'pending',
        ]);
        $line = $shipment->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 1]);
        $this->app->instance(FetchDeliveryRates::class, new class
        {
            public function handle(array $shippingAddress, array $packages, ?int $originInventoryId = null): array
            {
                return [['carrier_code' => 'jne', 'carrier_name' => 'JNE', 'service_code' => 'REG', 'service_name' => 'Reguler', 'amount' => 18000, 'currency' => 'IDR']];
            }
        });

        $staleMetadataBeforeOverride = json_decode((string) $order->metadata, true);

        resolve(OverrideAllocation::class)->handle($order, [[
            'shipment_line_id' => $line->id,
            'qty' => 1,
            'from_inventory_id' => $from->id,
            'to_inventory_id' => $to->id,
        ]], User::factory()->create());

        $this->assertSame([18000], OrderShipment::query()->where('order_id', $order->id)->pluck('cost')->map(static fn ($cost): int => (int) $cost)->all());
        $this->assertSame(109900, (int) $order->fresh()->price_amount);
        $this->assertSame([0, []], $this->reconcile());

        // Simulate a concurrent payment writer that refreshed metadata before
        // OverrideAllocation committed, then saved its stale JSON afterwards
        // (erasing allocation_shipping_variance): allocation_override_logs
        // still preserves price_delta = 0 so 109.900 passes and 117.900 fails.
        $staleMetadataBeforeOverride['midtrans'] = ['transaction_status' => 'settlement'];
        Order::query()->whereKey($order->id)->update(['metadata' => json_encode($staleMetadataBeforeOverride)]);
        $this->assertNull(data_get(json_decode((string) $order->fresh()->metadata, true), 'allocation_shipping_variance'));
        $this->assertSame([0, []], $this->reconcile());

        $order->refresh()->forceFill(['price_amount' => 117900])->save();
        PaymentTransaction::query()->where('reference', 'CAPTURE-RECOSTED')->update(['amount' => 117900]);

        [$exit, $lines] = $this->reconcile();

        $this->assertSame(['ORD-RECOSTED'], $this->ordersIn($lines, 'ORDER_TOTAL'), implode("\n", $lines));
        $this->assertSame(1, $exit);
    }

    /**
     * OverrideAllocation preserves charged_shipping_total across repeated
     * frozen reallocations — including when an unpaid move repriced the order
     * before payment (10.000 -> 18.000 unpaid/paid, then 18.000 -> 10.000 ->
     * 22.000 frozen). Reconcile proves the exact charged total (117.900 passes,
     * 109.900 fails ORDER_TOTAL). Legacy rows without charged_shipping_total
     * are classified AMBIGUOUS rather than falsely proved.
     */
    public function test_multiple_frozen_reallocations_preserve_and_verify_the_exact_charged_freight(): void
    {
        $wh1 = Inventory::factory()->create(['is_default' => true]);
        $wh2 = Inventory::factory()->create(['is_default' => false]);
        $wh3 = Inventory::factory()->create(['is_default' => false]);
        $product = Product::factory()->standard()->create();
        $product->mutateStock($wh1->id, 5);
        $product->mutateStock($wh2->id, 5);
        $product->mutateStock($wh3->id, 5);
        $actor = User::factory()->create();

        // 1. Checkout at 10.000 shipping (unpaid, unfrozen): unpaid move to 18.000 reprices to 117.900.
        $order = Order::factory()->create([
            'number' => 'ORD-UNPAID-THEN-FROZEN',
            'status' => OrderStatus::New,
            'payment_status' => PaymentStatus::Pending,
            'price_amount' => 109900,
            'tax_amount' => 9900,
            'currency_code' => 'IDR',
            'metadata' => json_encode(['checkout_totals' => ['shipping' => 10000, 'tax_inclusive' => true]]),
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'quantity' => 1, 'unit_price_amount' => 99900, 'discount_amount' => 0, 'tax_amount' => 9900]);
        $shipment = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $wh1->id,
            'carrier_code' => 'jne',
            'service_code' => 'REG',
            'cost' => 10000,
            'currency_code' => 'IDR',
            'status' => 'pending',
        ]);
        $line1 = $shipment->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 1]);

        $this->fakeDeliveryRate(18000);
        resolve(OverrideAllocation::class)->handle($order, [[
            'shipment_line_id' => $line1->id,
            'qty' => 1,
            'from_inventory_id' => $wh1->id,
            'to_inventory_id' => $wh2->id,
        ]], $actor);
        $this->assertSame(117900, (int) $order->fresh()->price_amount);

        // 2. Customer pays 117.900 (now frozen).
        $order->forceFill([
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => now(),
            'invoice_number' => 'INV-UNPAID-THEN-FROZEN',
        ])->save();
        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'driver' => 'manual',
            'type' => TransactionType::Capture,
            'status' => TransactionStatus::Success,
            'amount' => 117900,
            'currency_code' => 'IDR',
            'reference' => 'CAPTURE-UNPAID-THEN-FROZEN',
        ]);

        // 3. Frozen move #1 returns freight to 10.000, then frozen move #2 raises it to 22.000.
        $line2 = OrderShipment::query()->where('order_id', $order->id)->firstOrFail()->lines()->firstOrFail();
        $this->fakeDeliveryRate(10000);
        resolve(OverrideAllocation::class)->handle($order->fresh(), [[
            'shipment_line_id' => $line2->id,
            'qty' => 1,
            'from_inventory_id' => $wh2->id,
            'to_inventory_id' => $wh1->id,
        ]], $actor);

        $line3 = OrderShipment::query()->where('order_id', $order->id)->firstOrFail()->lines()->firstOrFail();
        $this->fakeDeliveryRate(22000);
        resolve(OverrideAllocation::class)->handle($order->fresh(), [[
            'shipment_line_id' => $line3->id,
            'qty' => 1,
            'from_inventory_id' => $wh1->id,
            'to_inventory_id' => $wh3->id,
        ]], $actor);

        $deltas = DB::table('allocation_override_logs')
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->pluck('payload')
            ->map(static fn (string $json): ?int => json_decode($json, true)['price_delta'] ?? null)
            ->all();
        $this->assertSame([8000, 0, 0], $deltas);

        // Legitimate total 117.900 passes cleanly.
        $this->assertSame([0, []], $this->reconcile());

        // Tampered total 109.900 (original checkout shipping, NOT what was charged) fails ORDER_TOTAL.
        $order->refresh()->forceFill(['price_amount' => 109900])->save();
        PaymentTransaction::query()->where('reference', 'CAPTURE-UNPAID-THEN-FROZEN')->update(['amount' => 109900]);
        [$exit, $lines] = $this->reconcile();
        $this->assertSame(['ORD-UNPAID-THEN-FROZEN'], $this->ordersIn($lines, 'ORDER_TOTAL'), implode("\n", $lines));
        $this->assertSame(1, $exit);

        // Pre-patch override logs lacking price_delta: must be AMBIGUOUS for
        // both 117.900 and 109.900, and ORDER_TOTAL below goods (90.000).
        foreach (DB::table('allocation_override_logs')->where('order_id', $order->id)->get(['id', 'payload']) as $row) {
            $decoded = json_decode((string) $row->payload, true);
            unset($decoded['price_delta']);
            DB::table('allocation_override_logs')->where('id', $row->id)->update(['payload' => json_encode($decoded)]);
        }
        $order->forceFill(['price_amount' => 109900])->save();
        [$exit, $lines] = $this->reconcile();
        $this->assertSame(['ORD-UNPAID-THEN-FROZEN'], $this->ordersIn($lines, 'AMBIGUOUS'), implode("\n", $lines));
        $this->assertSame(2, $exit);

        $order->forceFill(['price_amount' => 117900])->save();
        PaymentTransaction::query()->where('reference', 'CAPTURE-UNPAID-THEN-FROZEN')->update(['amount' => 117900]);
        [$exit, $lines] = $this->reconcile();
        $this->assertSame(['ORD-UNPAID-THEN-FROZEN'], $this->ordersIn($lines, 'AMBIGUOUS'), implode("\n", $lines));
        $this->assertSame(2, $exit);

        $order->forceFill(['price_amount' => 90000])->save();
        PaymentTransaction::query()->where('reference', 'CAPTURE-UNPAID-THEN-FROZEN')->update(['amount' => 90000]);
        [$exit, $lines] = $this->reconcile();
        $this->assertSame(['ORD-UNPAID-THEN-FROZEN'], $this->ordersIn($lines, 'ORDER_TOTAL'), implode("\n", $lines));
        $this->assertSame(1, $exit);
    }

    /**
     * Paid order with two parcels (10.000 + 15.000 = 25.000 shipping, 100.000
     * goods, 125.000 paid). First parcel is cancelled; second is reallocated
     * from 15.000 to 18.000. OverrideAllocation must NOT overwrite charged
     * freight with the live-only subtotal (15.000): with checkout_totals it
     * preserves 25.000 (passes clean, rejects tampered 115.000); without
     * checkout_totals it omits charged_shipping_total so reconcile marks it
     * AMBIGUOUS instead of falsely flagging ORDER_TOTAL.
     */
    public function test_a_cancelled_parcel_before_reallocation_does_not_corrupt_recorded_charged_freight(): void
    {
        $wh1 = Inventory::factory()->create(['is_default' => true]);
        $wh2 = Inventory::factory()->create(['is_default' => false]);
        $wh3 = Inventory::factory()->create(['is_default' => false]);
        $p1 = Product::factory()->standard()->create();
        $p2 = Product::factory()->standard()->create();
        $p1->mutateStock($wh1->id, 5);
        $p2->mutateStock($wh2->id, 5);
        $p2->mutateStock($wh3->id, 5);
        $actor = User::factory()->create();

        // Case 1: With checkout_totals.shipping recorded -> charged_shipping_total preserves 25.000.
        $order = Order::factory()->create([
            'number' => 'ORD-CANCELLED-PARCEL',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => now(),
            'invoice_number' => 'INV-CANCELLED-PARCEL',
            'price_amount' => 125000,
            'tax_amount' => 0,
            'currency_code' => 'IDR',
            'metadata' => json_encode(['checkout_totals' => ['shipping' => 25000, 'tax_inclusive' => true]]),
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'quantity' => 1, 'unit_price_amount' => 100000, 'discount_amount' => 0, 'tax_amount' => 0]);
        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'driver' => 'manual',
            'type' => TransactionType::Capture,
            'status' => TransactionStatus::Success,
            'amount' => 125000,
            'currency_code' => 'IDR',
            'reference' => 'CAPTURE-CANCELLED-PARCEL',
        ]);
        $parcel1 = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $wh1->id,
            'carrier_code' => 'jne',
            'service_code' => 'REG',
            'cost' => 10000,
            'currency_code' => 'IDR',
            'status' => 'cancelled',
        ]);
        $parcel1->lines()->create(['purchasable_type' => $p1->getMorphClass(), 'purchasable_id' => $p1->id, 'qty' => 1]);
        $parcel2 = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $wh2->id,
            'carrier_code' => 'jne',
            'service_code' => 'REG',
            'cost' => 15000,
            'currency_code' => 'IDR',
            'status' => 'pending',
        ]);
        $line2 = $parcel2->lines()->create(['purchasable_type' => $p2->getMorphClass(), 'purchasable_id' => $p2->id, 'qty' => 1]);

        $this->fakeDeliveryRate(18000);
        resolve(OverrideAllocation::class)->handle($order, [[
            'shipment_line_id' => $line2->id,
            'qty' => 1,
            'from_inventory_id' => $wh2->id,
            'to_inventory_id' => $wh3->id,
        ]], $actor);

        $this->assertSame([0, []], $this->reconcile());

        // Tampered total matching live-only subtotal (100.000 + 15.000 = 115.000) fails ORDER_TOTAL.
        $order->refresh()->forceFill(['price_amount' => 115000])->save();
        PaymentTransaction::query()->where('reference', 'CAPTURE-CANCELLED-PARCEL')->update(['amount' => 115000]);
        [$exit, $lines] = $this->reconcile();
        $this->assertSame(['ORD-CANCELLED-PARCEL'], $this->ordersIn($lines, 'ORDER_TOTAL'), implode("\n", $lines));
        $this->assertSame(1, $exit);

        // Restore case 1 to clean before verifying Case 2 (no checkout_totals -> AMBIGUOUS, never ORDER_TOTAL).
        $order->forceFill(['price_amount' => 125000])->save();
        PaymentTransaction::query()->where('reference', 'CAPTURE-CANCELLED-PARCEL')->update(['amount' => 125000]);

        $legacy = Order::factory()->create([
            'number' => 'ORD-CANCELLED-PARCEL-LEGACY',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => now(),
            'invoice_number' => 'INV-CANCELLED-PARCEL-LEGACY',
            'price_amount' => 125000,
            'tax_amount' => 0,
            'currency_code' => 'IDR',
            'metadata' => null,
        ]);
        OrderItem::factory()->create(['order_id' => $legacy->id, 'quantity' => 1, 'unit_price_amount' => 100000, 'discount_amount' => 0, 'tax_amount' => 0]);
        PaymentTransaction::query()->create([
            'order_id' => $legacy->id,
            'driver' => 'manual',
            'type' => TransactionType::Capture,
            'status' => TransactionStatus::Success,
            'amount' => 125000,
            'currency_code' => 'IDR',
            'reference' => 'CAPTURE-CANCELLED-PARCEL-LEGACY',
        ]);
        $legacyP1 = OrderShipment::query()->create([
            'order_id' => $legacy->id,
            'inventory_id' => $wh1->id,
            'carrier_code' => 'jne',
            'service_code' => 'REG',
            'cost' => 10000,
            'currency_code' => 'IDR',
            'status' => 'cancelled',
        ]);
        $legacyP1->lines()->create(['purchasable_type' => $p1->getMorphClass(), 'purchasable_id' => $p1->id, 'qty' => 1]);
        $legacyP2 = OrderShipment::query()->create([
            'order_id' => $legacy->id,
            'inventory_id' => $wh2->id,
            'carrier_code' => 'jne',
            'service_code' => 'REG',
            'cost' => 15000,
            'currency_code' => 'IDR',
            'status' => 'pending',
        ]);
        $legacyLine2 = $legacyP2->lines()->create(['purchasable_type' => $p2->getMorphClass(), 'purchasable_id' => $p2->id, 'qty' => 1]);

        resolve(OverrideAllocation::class)->handle($legacy, [[
            'shipment_line_id' => $legacyLine2->id,
            'qty' => 1,
            'from_inventory_id' => $wh2->id,
            'to_inventory_id' => $wh3->id,
        ]], $actor);

        [$exit, $lines] = $this->reconcile();
        $this->assertSame([], $this->ordersIn($lines, 'ORDER_TOTAL'), implode("\n", $lines));
        $this->assertSame(['ORD-CANCELLED-PARCEL-LEGACY'], $this->ordersIn($lines, 'AMBIGUOUS'), implode("\n", $lines));
        $this->assertSame(2, $exit);
    }

    /**
     * When all parcels on an active order were cancelled and staff creates a
     * manual recovery OrderShipping, MirrorManualShopperShipping keeps the
     * cancelled parcel and copies its cost (11.000) into the new manual
     * replacement (metadata.recovered_from_order_shipping_id). Reconcile must
     * not double-count that freight: 100.000 goods + 11.000 exclusive tax +
     * 11.000 freight = 122.000 passes cleanly, and 133.000 fails ORDER_TOTAL.
     */
    public function test_a_recovered_manual_shipment_does_not_double_count_cancelled_freight(): void
    {
        $inventory = Inventory::factory()->create(['is_default' => true]);
        $carrier = Carrier::query()->create(['name' => 'Manual', 'slug' => 'manual-rec', 'driver' => 'manual', 'is_enabled' => true]);
        $product = Product::factory()->standard()->create();
        $order = Order::factory()->create([
            'number' => 'ORD-MANUAL-RECOVERED',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => now(),
            'invoice_number' => 'INV-MANUAL-RECOVERED',
            'price_amount' => 122000,
            'tax_amount' => 11000,
            'currency_code' => 'IDR',
            'metadata' => json_encode(['checkout_totals' => ['shipping' => 11000, 'tax_inclusive' => false]]),
        ]);
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_type' => $product->getMorphClass(),
            'quantity' => 1,
            'unit_price_amount' => 100000,
            'discount_amount' => 0,
            'tax_amount' => 11000,
        ]);
        OrderTaxLine::query()->create([
            'taxable_type' => $item->getMorphClass(),
            'taxable_id' => $item->id,
            'code' => 'PPN',
            'name' => 'PPN',
            'rate' => 11,
            'amount' => 11000,
        ]);
        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'driver' => 'manual',
            'type' => TransactionType::Capture,
            'status' => TransactionStatus::Success,
            'amount' => 122000,
            'currency_code' => 'IDR',
            'reference' => 'CAPTURE-MANUAL-RECOVERED',
        ]);
        $cancelled = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $inventory->id,
            'driver' => 'komerce',
            'carrier_code' => 'jne',
            'service_code' => 'REG',
            'cost' => 11000,
            'currency_code' => 'IDR',
            'status' => 'cancelled',
        ]);
        $cancelled->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 1]);

        $manualShipping = OrderShipping::query()->create([
            'order_id' => $order->id,
            'carrier_id' => $carrier->id,
            'tracking_number' => 'MANUAL-REC-001',
        ]);
        resolve(MirrorManualShopperShipping::class)->handle($manualShipping);

        $this->assertSame(2, OrderShipment::query()->where('order_id', $order->id)->count());
        $this->assertSame(22000, (int) OrderShipment::query()->where('order_id', $order->id)->sum('cost'));

        // Legitimate total 122.000 passes cleanly.
        $this->assertSame([0, []], $this->reconcile());

        // Reshipping the manually recovered parcel must also never double-count freight.
        $recoveredShipment = OrderShipment::query()->where('order_id', $order->id)->where('status', '!=', 'cancelled')->sole();
        $recoveredShipment->forceFill(['status' => 'returned'])->save();
        resolve(ReshipOrderShipment::class)->handle($recoveredShipment->fresh(), User::factory()->create());
        $this->assertSame(3, OrderShipment::query()->where('order_id', $order->id)->count());
        $this->assertSame([0, []], $this->reconcile());

        // Tampered double-counted total 133.000 fails ORDER_TOTAL.
        $order->refresh()->forceFill(['price_amount' => 133000])->save();
        PaymentTransaction::query()->where('reference', 'CAPTURE-MANUAL-RECOVERED')->update(['amount' => 133000]);
        [$exit, $lines] = $this->reconcile();
        $this->assertSame(['ORD-MANUAL-RECOVERED'], $this->ordersIn($lines, 'ORDER_TOTAL'), implode("\n", $lines));
        $this->assertSame(1, $exit);

        // Restore first order clean, then verify free-shipping recovery when the
        // carrier option price increased to 15.000 after checkout: original 0
        // freight must hold (111.000 passes cleanly, 126.000 fails ORDER_TOTAL).
        $order->forceFill(['price_amount' => 122000])->save();
        PaymentTransaction::query()->where('reference', 'CAPTURE-MANUAL-RECOVERED')->update(['amount' => 122000]);

        $option = CarrierOption::query()->create([
            'carrier_id' => $carrier->id,
            'zone_id' => Zone::factory()->create()->id,
            'name' => 'Promo Ongkir',
            'price' => 15000,
            'is_enabled' => true,
        ]);
        $freeOrder = Order::factory()->create([
            'number' => 'ORD-FREE-SHIP-RECOVERED',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => now(),
            'invoice_number' => 'INV-FREE-SHIP-RECOVERED',
            'shipping_option_id' => $option->id,
            'price_amount' => 111000,
            'tax_amount' => 11000,
            'currency_code' => 'IDR',
            'metadata' => json_encode(['checkout_totals' => ['shipping' => 0, 'tax_inclusive' => false]]),
        ]);
        $freeItem = OrderItem::factory()->create([
            'order_id' => $freeOrder->id,
            'product_id' => $product->id,
            'product_type' => $product->getMorphClass(),
            'quantity' => 1,
            'unit_price_amount' => 100000,
            'discount_amount' => 0,
            'tax_amount' => 11000,
        ]);
        OrderTaxLine::query()->create([
            'taxable_type' => $freeItem->getMorphClass(),
            'taxable_id' => $freeItem->id,
            'code' => 'PPN',
            'name' => 'PPN',
            'rate' => 11,
            'amount' => 11000,
        ]);
        PaymentTransaction::query()->create([
            'order_id' => $freeOrder->id,
            'driver' => 'manual',
            'type' => TransactionType::Capture,
            'status' => TransactionStatus::Success,
            'amount' => 111000,
            'currency_code' => 'IDR',
            'reference' => 'CAPTURE-FREE-SHIP-RECOVERED',
        ]);
        $freeCancelled = OrderShipment::query()->create([
            'order_id' => $freeOrder->id,
            'inventory_id' => $inventory->id,
            'driver' => 'komerce',
            'carrier_code' => 'jne',
            'service_code' => 'REG',
            'cost' => 0,
            'currency_code' => 'IDR',
            'status' => 'cancelled',
        ]);
        $freeCancelled->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 1]);

        $freeRecovery = OrderShipping::query()->create([
            'order_id' => $freeOrder->id,
            'carrier_id' => $carrier->id,
            'tracking_number' => 'MANUAL-REC-FREE',
        ]);
        resolve(MirrorManualShopperShipping::class)->handle($freeRecovery);

        $this->assertSame(15000, (int) OrderShipment::query()->where('order_id', $freeOrder->id)->where('status', '!=', 'cancelled')->sole()->cost);
        $this->assertSame([0, []], $this->reconcile());

        $freeOrder->refresh()->forceFill(['price_amount' => 126000])->save();
        PaymentTransaction::query()->where('reference', 'CAPTURE-FREE-SHIP-RECOVERED')->update(['amount' => 126000]);
        [$exit, $lines] = $this->reconcile();
        $this->assertSame(['ORD-FREE-SHIP-RECOVERED'], $this->ordersIn($lines, 'ORDER_TOTAL'), implode("\n", $lines));
        $this->assertSame(1, $exit);
    }

    /**
     * Original returned parcel A (10.000, superseded by active reship C with
     * cost 0) + pending parcel B (15.000) = 25.000 freight, 100.000 goods,
     * 125.000 paid. Moving parcel B into reship C via OverrideAllocation
     * reprices C to 25.000 (variance = 0, so no variance metadata is written).
     * Reconcile must exclude superseded ancestor A and verify 125.000 cleanly
     * while flagging 135.000 as ORDER_TOTAL.
     */
    public function test_a_repriced_reshipment_does_not_double_count_its_superseded_ancestor(): void
    {
        $wh1 = Inventory::factory()->create(['is_default' => true]);
        $wh2 = Inventory::factory()->create(['is_default' => false]);
        $p1 = Product::factory()->standard()->create();
        $p2 = Product::factory()->standard()->create();
        $p1->mutateStock($wh1->id, 5);
        $p2->mutateStock($wh1->id, 5);
        $p2->mutateStock($wh2->id, 5);
        $actor = User::factory()->create();

        $order = Order::factory()->create([
            'number' => 'ORD-RESHIP-REPRICED',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => now(),
            'invoice_number' => 'INV-RESHIP-REPRICED',
            'price_amount' => 125000,
            'tax_amount' => 0,
            'currency_code' => 'IDR',
            'metadata' => json_encode(['checkout_totals' => ['shipping' => 25000, 'tax_inclusive' => true]]),
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'quantity' => 1, 'unit_price_amount' => 100000, 'discount_amount' => 0, 'tax_amount' => 0]);
        PaymentTransaction::query()->create([
            'order_id' => $order->id,
            'driver' => 'manual',
            'type' => TransactionType::Capture,
            'status' => TransactionStatus::Success,
            'amount' => 125000,
            'currency_code' => 'IDR',
            'reference' => 'CAPTURE-RESHIP-REPRICED',
        ]);

        $ancestor = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $wh1->id,
            'carrier_code' => 'jne',
            'service_code' => 'REG',
            'cost' => 10000,
            'currency_code' => 'IDR',
            'status' => 'returned',
        ]);
        $ancestor->lines()->create(['purchasable_type' => $p1->getMorphClass(), 'purchasable_id' => $p1->id, 'qty' => 1]);

        $reship = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $wh2->id,
            'carrier_code' => 'jne',
            'service_code' => 'REG',
            'cost' => 0,
            'currency_code' => 'IDR',
            'status' => 'pending',
            'metadata' => ['reship_of_shipment_id' => $ancestor->id],
        ]);
        $reship->lines()->create(['purchasable_type' => $p1->getMorphClass(), 'purchasable_id' => $p1->id, 'qty' => 1]);
        $ancestor->forceFill(['metadata' => ['reshipped_to_shipment_id' => $reship->id]])->save();

        $pending = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $wh1->id,
            'carrier_code' => 'jne',
            'service_code' => 'REG',
            'cost' => 15000,
            'currency_code' => 'IDR',
            'status' => 'pending',
        ]);
        $pendingLine = $pending->lines()->create(['purchasable_type' => $p2->getMorphClass(), 'purchasable_id' => $p2->id, 'qty' => 1]);

        $this->fakeDeliveryRate(25000);
        resolve(OverrideAllocation::class)->handle($order, [[
            'shipment_line_id' => $pendingLine->id,
            'qty' => 1,
            'from_inventory_id' => $wh1->id,
            'to_inventory_id' => $wh2->id,
        ]], $actor);

        $this->assertSame(35000, (int) OrderShipment::query()->where('order_id', $order->id)->sum('cost'));
        $this->assertNull(data_get(json_decode((string) $order->fresh()->metadata, true), 'allocation_shipping_variance'));

        // Legitimate total 125.000 passes cleanly.
        $this->assertSame([0, []], $this->reconcile());

        // Cancelling the repriced Rp25.000 replacement and reshipping the original
        // Rp10.000 ancestor again must still verify 125.000 cleanly and reject 135.000.
        $reship->refresh()->forceFill(['status' => 'cancelled'])->save();
        resolve(ReshipOrderShipment::class)->handle($ancestor->fresh(), $actor);
        $this->assertSame(3, OrderShipment::query()->where('order_id', $order->id)->count());
        $this->assertSame([0, []], $this->reconcile());

        // Tampered double-counted total 135.000 fails ORDER_TOTAL.
        $order->refresh()->forceFill(['price_amount' => 135000])->save();
        PaymentTransaction::query()->where('reference', 'CAPTURE-RESHIP-REPRICED')->update(['amount' => 135000]);
        [$exit, $lines] = $this->reconcile();
        $this->assertSame(['ORD-RESHIP-REPRICED'], $this->ordersIn($lines, 'ORDER_TOTAL'), implode("\n", $lines));
        $this->assertSame(1, $exit);
    }

    private function fakeDeliveryRate(int $amount): void
    {
        $this->app->instance(FetchDeliveryRates::class, new class($amount)
        {
            public function __construct(private int $amount) {}

            public function handle(array $shippingAddress, array $packages, ?int $originInventoryId = null): array
            {
                return [['carrier_code' => 'jne', 'carrier_name' => 'JNE', 'service_code' => 'REG', 'service_name' => 'Reguler', 'amount' => $this->amount, 'currency' => 'IDR']];
            }
        });
    }

    /** $taxInclusive: what checkout recorded in metadata.checkout_totals (null: an order placed before it did). */
    private function order(string $number, int $price, int $unit, ?float $rate, int $lineTax, int $shipping, int $discount = 0, ?bool $taxInclusive = null): void
    {
        $order = Order::factory()->create([
            'number' => $number,
            'status' => 'new',
            'payment_status' => 'pending',
            'price_amount' => $price,
            'tax_amount' => $lineTax,
            'metadata' => $taxInclusive === null ? null : json_encode(['checkout_totals' => ['shipping' => $shipping, 'tax_inclusive' => $taxInclusive]]),
        ]);
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'quantity' => 1,
            'unit_price_amount' => $unit,
            'discount_amount' => $discount,
            'tax_amount' => $lineTax,
        ]);
        if ($rate !== null) {
            OrderTaxLine::query()->create([
                'taxable_type' => $item->getMorphClass(),
                'taxable_id' => $item->id,
                'code' => 'PPN',
                'name' => 'PPN',
                'rate' => $rate,
                'amount' => $lineTax,
            ]);
        }
        DB::table('order_shipments')->insert([
            'order_id' => $order->id,
            'inventory_id' => Inventory::factory()->create()->id,
            'cost' => $shipping,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array{int, list<string>} */
    private function reconcile(): array
    {
        $process = new Process(
            [PHP_BINARY, base_path('scripts/qa/reconcile.php'), '--all'],
            base_path(),
            ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->database, 'DB_URL' => ''],
        );
        $process->run();

        $lines = array_values(array_filter(explode("\n", trim($process->getOutput()))));
        $this->assertStringContainsString('order(s) checked on sqlite', $process->getErrorOutput());

        return [(int) $process->getExitCode(), $lines];
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function ordersIn(array $lines, string $check): array
    {
        $orders = [];
        foreach ($lines as $line) {
            if (preg_match('/^'.$check.' order (\S+):/', $line, $match) === 1) {
                $orders[] = $match[1];
            }
        }
        sort($orders);

        return $orders;
    }
}
