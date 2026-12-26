<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier5;

use App\Actions\Account\CancelCustomerOrder;
use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\Orders\CancelOrderWithProviders;
use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Actions\Shipping\ReshipOrderShipment;
use App\Actions\Shipping\SyncOrderShippingFromShipments;
use App\Actions\Stock\ReturnWithdrawnParcelStock;
use App\Actions\Warehouse\OverrideAllocation;
use App\Livewire\Shopper\OrderAllocationOverride;
use App\Livewire\Shopper\OrderSummary;
use App\Models\OrderShipment;
use App\Models\OrderShipmentLine;
use App\Shipping\ShipmentMetadata;
use App\Support\OrderShipmentOpsPresenter;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShipmentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\OrderShipping;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;

final class Iteration12AdversarialRemediationTest extends VendorPackageTierTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireModules('Komerce');
    }

    public function test_finding_1_reshipment_is_locked_from_override_and_shipping_totals_never_double_count(): void
    {
        $this->applyTier('komship');

        $admin = $this->fixtures->createAdmin();
        $customer = $this->fixtures->createVerifiedCustomer();
        $inv1 = $this->fixtures->inventory;
        $inv2 = $this->fixtures->ensureSecondInventory();
        $inv3 = Inventory::factory()->create([
            'name' => 'Gudang Surabaya',
            'is_default' => false,
            'country_id' => $this->fixtures->country->id,
            'city' => 'Surabaya',
            'postal_code' => '60111',
            'rajaongkir_origin_id' => '17250',
        ]);

        // Part A: A reshipped parcel itself is locked from OverrideAllocation and Cpanel override UI.
        $p1 = $this->fixtures->createStockedProduct(100000, 10, 500, $inv1);
        $p1->mutateStock($inv2->id, 10);

        ['order' => $codSingleOrder, 'shipment' => $singleOrigin] = $this->fixtures->createOrderWithShipment(
            $customer,
            [
                'number' => 'ORD-F1-LOCKED-RESHIP',
                'status' => OrderStatus::Processing,
                'payment_status' => PaymentStatus::Pending,
                'shipping_status' => ShippingStatus::Returned,
                'payment_method_id' => $this->fixtures->paymentMethods['cod']->id,
                'shipping_option_id' => null,
                'price_amount' => 112000,
            ],
            [
                'driver' => 'komerce',
                'status' => NormalizeShipmentStatus::RETURNED,
                'awb' => 'AWB-F1-SINGLE',
                'tracking_number' => 'AWB-F1-SINGLE',
                'cost' => 12000,
            ],
            null,
            $p1,
            $inv1,
        );

        $singleReship = resolve(ReshipOrderShipment::class)->handle($singleOrigin->fresh(), $admin);
        $this->assertSame(0, $singleReship->cost);

        $presenter = resolve(OrderShipmentOpsPresenter::class);
        $cards = collect($presenter->shipments($codSingleOrder->fresh()))->keyBy('id');
        $this->assertFalse($cards[$singleOrigin->id]['can_override']);
        $this->assertFalse($cards[$singleReship->id]['can_override']);

        Livewire::actingAs($admin)
            ->test(OrderAllocationOverride::class, ['order' => $codSingleOrder->fresh()])
            ->assertViewHas('canOverride', false);

        $singleReshipLine = OrderShipmentLine::query()->where('order_shipment_id', $singleReship->id)->sole();

        try {
            resolve(OverrideAllocation::class)->handle($codSingleOrder->fresh(), [[
                'shipment_line_id' => $singleReshipLine->id,
                'purchasable_type' => $p1->getMorphClass(),
                'purchasable_id' => $p1->id,
                'qty' => 1,
                'from_inventory_id' => $inv1->id,
                'to_inventory_id' => $inv2->id,
            ]], $admin);
            $this->fail('Expected OverrideAllocation to refuse overriding a reshipment.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('shipment', $e->errors());
        }

        $singleShipments = OrderShipment::query()->where('order_id', $codSingleOrder->id)->get();
        $this->assertNotNull(OrderShipment::query()->find($singleReship->id));
        $this->assertTrue(ShipmentMetadata::isSupersededByReship($singleOrigin->fresh(), $singleShipments));
        $this->assertSame(112000, $codSingleOrder->fresh()->price_amount);

        $this->webShowOrder($customer, $codSingleOrder->fresh())
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary.shipping', 12000));
        $this->apiShowOrder($customer, $codSingleOrder->number)
            ->assertOk()
            ->assertJsonPath('data.totals.shipping', 12000)
            ->assertJsonPath('data.breakdown.shipping', 12000);
        Livewire::actingAs($admin)
            ->test(OrderSummary::class, ['order' => $codSingleOrder->fresh()])
            ->assertViewHas('shippingPrice', 12000.0);

        // Part B: Merging a non-reship sibling into a reshipment on an unpaid COD split order
        // uses effectiveCost() for oldShippingTotal (never double-charging order.price_amount)
        // and Web/API/Cpanel/Invoice shipping totals never double-count superseded + replacement.
        $p2 = $this->fixtures->createStockedProduct(150000, 10, 500, $inv1);
        $p2->mutateStock($inv2->id, 10);

        ['order' => $codSplitOrder, 'shipment' => $splitOrigin1] = $this->fixtures->createOrderWithShipment(
            $customer,
            [
                'number' => 'ORD-F1-COD-MERGE',
                'status' => OrderStatus::Processing,
                'payment_status' => PaymentStatus::Pending,
                'shipping_status' => ShippingStatus::PartiallyReturned,
                'payment_method_id' => $this->fixtures->paymentMethods['cod']->id,
                'shipping_option_id' => null,
                'price_amount' => 274000,
            ],
            [
                'driver' => 'komerce',
                'status' => NormalizeShipmentStatus::RETURNED,
                'awb' => 'AWB-F1-SPLIT-1',
                'tracking_number' => 'AWB-F1-SPLIT-1',
                'cost' => 12000,
            ],
            null,
            $p1,
            $inv2,
        );

        OrderItem::query()->create([
            'order_id' => $codSplitOrder->id,
            'name' => $p2->name,
            'sku' => $p2->sku ?? 'SKU-F1-2',
            'product_type' => $p2->getMorphClass(),
            'product_id' => $p2->id,
            'quantity' => 1,
            'unit_price_amount' => 150000,
        ]);

        $splitReship1 = resolve(ReshipOrderShipment::class)->handle($splitOrigin1->fresh(), $admin);

        $splitSibling2 = OrderShipment::query()->create([
            'order_id' => $codSplitOrder->id,
            'inventory_id' => $inv1->id,
            'driver' => 'komerce',
            'carrier_id' => $this->fixtures->carriers['jne']->id,
            'carrier_code' => 'jne',
            'carrier_name' => 'JNE Express',
            'service_code' => 'REG',
            'service_name' => 'REG',
            'cost' => 12000,
            'currency_code' => 'IDR',
            'status' => NormalizeShipmentStatus::PENDING,
        ]);
        $splitSibling2Line = $splitSibling2->lines()->create([
            'purchasable_type' => $p2->getMorphClass(),
            'purchasable_id' => $p2->id,
            'qty' => 1,
        ]);

        $this->app->instance(FetchDeliveryRates::class, new class
        {
            /** @param  array<string, mixed>  $shippingAddress
             * @param  list<array<string, mixed>>  $packages
             * @return list<array<string, mixed>> */
            public function handle(array $shippingAddress, array $packages, ?int $inventoryId = null, int $itemValue = 0): array
            {
                return [[
                    'driver' => 'komerce',
                    'carrier_id' => null,
                    'carrier_code' => 'jne',
                    'carrier_name' => 'JNE Express',
                    'service_code' => 'REG',
                    'service_name' => 'REG',
                    'amount' => $inventoryId === 3 ? 15000 : 18000,
                    'cost' => $inventoryId === 3 ? 15000 : 18000,
                    'currency_code' => 'IDR',
                ]];
            }
        });

        resolve(OverrideAllocation::class)->handle($codSplitOrder->fresh(), [[
            'shipment_line_id' => $splitSibling2Line->id,
            'purchasable_type' => $p2->getMorphClass(),
            'purchasable_id' => $p2->id,
            'qty' => 1,
            'from_inventory_id' => $inv1->id,
            'to_inventory_id' => $inv2->id,
        ]], $admin);

        $this->assertNull(OrderShipment::query()->find($splitSibling2->id));
        $this->assertSame(18000, $splitReship1->fresh()->cost);
        $this->assertSame(268000, $codSplitOrder->fresh()->price_amount);

        $this->webShowOrder($customer, $codSplitOrder->fresh())
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary.shipping', 18000));
        $this->apiShowOrder($customer, $codSplitOrder->number)
            ->assertOk()
            ->assertJsonPath('data.totals.shipping', 18000)
            ->assertJsonPath('data.breakdown.shipping', 18000);
        Livewire::actingAs($admin)
            ->test(OrderSummary::class, ['order' => $codSplitOrder->fresh()])
            ->assertViewHas('shippingPrice', 18000.0);
        $this->actingAs($customer)
            ->get(route('account.orders.invoice', $codSplitOrder))
            ->assertOk()
            ->assertViewHas('shippingAmount', 18000);

        // Part C: Non-reship sibling override on a paid order that also contains an untouched reshipment
        // records accurate allocation_shipping_variance using effectiveCost().
        $p1->mutateStock($inv3->id, 5);
        $p2->mutateStock($inv3->id, 5);

        ['order' => $paidSplitOrder, 'shipment' => $paidOrigin1] = $this->fixtures->createOrderWithShipment(
            $customer,
            [
                'number' => 'ORD-F1-PAID-VARIANCE',
                'status' => OrderStatus::Processing,
                'payment_status' => PaymentStatus::Paid,
                'shipping_status' => ShippingStatus::PartiallyReturned,
                'shipping_option_id' => null,
                'price_amount' => 274000,
            ],
            [
                'driver' => 'komerce',
                'status' => NormalizeShipmentStatus::RETURNED,
                'awb' => 'AWB-F1-PAID-1',
                'tracking_number' => 'AWB-F1-PAID-1',
                'cost' => 12000,
            ],
            null,
            $p1,
            $inv1,
        );

        OrderItem::query()->create([
            'order_id' => $paidSplitOrder->id,
            'name' => $p2->name,
            'sku' => $p2->sku ?? 'SKU-F1-3',
            'product_type' => $p2->getMorphClass(),
            'product_id' => $p2->id,
            'quantity' => 1,
            'unit_price_amount' => 150000,
        ]);

        resolve(ReshipOrderShipment::class)->handle($paidOrigin1->fresh(), $admin);

        $paidSibling2 = OrderShipment::query()->create([
            'order_id' => $paidSplitOrder->id,
            'inventory_id' => $inv2->id,
            'driver' => 'komerce',
            'carrier_id' => $this->fixtures->carriers['jne']->id,
            'carrier_code' => 'jne',
            'carrier_name' => 'JNE Express',
            'service_code' => 'REG',
            'service_name' => 'REG',
            'cost' => 12000,
            'currency_code' => 'IDR',
            'status' => NormalizeShipmentStatus::PENDING,
        ]);
        $paidSibling2Line = $paidSibling2->lines()->create([
            'purchasable_type' => $p2->getMorphClass(),
            'purchasable_id' => $p2->id,
            'qty' => 1,
        ]);

        $this->app->instance(FetchDeliveryRates::class, new class
        {
            /** @param  array<string, mixed>  $shippingAddress
             * @param  list<array<string, mixed>>  $packages
             * @return list<array<string, mixed>> */
            public function handle(array $shippingAddress, array $packages, ?int $inventoryId = null, int $itemValue = 0): array
            {
                return [[
                    'driver' => 'komerce',
                    'carrier_id' => null,
                    'carrier_code' => 'jne',
                    'carrier_name' => 'JNE Express',
                    'service_code' => 'REG',
                    'service_name' => 'REG',
                    'amount' => 15000,
                    'cost' => 15000,
                    'currency_code' => 'IDR',
                ]];
            }
        });

        resolve(OverrideAllocation::class)->handle($paidSplitOrder->fresh(), [[
            'shipment_line_id' => $paidSibling2Line->id,
            'purchasable_type' => $p2->getMorphClass(),
            'purchasable_id' => $p2->id,
            'qty' => 1,
            'from_inventory_id' => $inv2->id,
            'to_inventory_id' => $inv3->id,
        ]], $admin);

        $paidMeta = json_decode((string) $paidSplitOrder->fresh()->getAttributes()['metadata'], true);
        $this->assertSame(24000, data_get($paidMeta, 'allocation_shipping_variance.old_shipping_total'));
        $this->assertSame(27000, data_get($paidMeta, 'allocation_shipping_variance.new_shipping_total'));
        $this->assertSame(3000, data_get($paidMeta, 'allocation_shipping_variance.variance'));
        $this->assertSame(274000, $paidSplitOrder->fresh()->price_amount);

        $this->webShowOrder($customer, $paidSplitOrder->fresh())
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary.shipping', 27000));
        $this->apiShowOrder($customer, $paidSplitOrder->number)
            ->assertOk()
            ->assertJsonPath('data.totals.shipping', 27000);
        Livewire::actingAs($admin)
            ->test(OrderSummary::class, ['order' => $paidSplitOrder->fresh()])
            ->assertViewHas('shippingPrice', 27000.0);

        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), 'tariff') || str_contains($request->url(), 'calculate'));
    }

    public function test_finding_2_cancel_order_and_release_stock_exclude_superseded_reshipped_parcels(): void
    {
        $this->applyTier('keyless');

        $admin = $this->fixtures->createAdmin();
        $customer = $this->fixtures->createVerifiedCustomer();
        $product = $this->fixtures->createStockedProduct(100000, 12, 500, $this->fixtures->inventory);

        // Part A: Order with AWB-bearing returned s1 + synced OrderShipping row, reshipped to pending s2.
        ['order' => $orderA, 'shipment' => $s1] = $this->fixtures->createOrderWithShipment(
            $customer,
            [
                'number' => 'ORD-F2-CANCEL-RESHIP',
                'status' => OrderStatus::Processing,
                'payment_status' => PaymentStatus::Pending,
                'shipping_status' => ShippingStatus::Returned,
                'payment_method_id' => $this->fixtures->paymentMethods['cod']->id,
                'price_amount' => 115000,
            ],
            [
                'driver' => 'manual',
                'carrier_id' => $this->fixtures->carriers['manual']->id,
                'carrier_code' => 'manual',
                'status' => NormalizeShipmentStatus::RETURNED,
                'awb' => 'AWB-F2-1',
                'tracking_number' => 'AWB-F2-1',
                'cost' => 15000,
            ],
            null,
            $product,
            $this->fixtures->inventory,
        );
        // Simulate checkout stock reservation for the 1 ordered unit (12 -> 11).
        $product->decreaseStock($this->fixtures->inventory->id, 1);
        $this->assertSame(11, $product->fresh()->stockInventory($this->fixtures->inventory->id));

        resolve(SyncOrderShippingFromShipments::class)->handle($orderA->fresh());

        $s2 = resolve(ReshipOrderShipment::class)->handle($s1->fresh(), $admin);
        $this->assertSame(NormalizeShipmentStatus::PENDING, $s2->status);
        $this->assertSame(ShippingStatus::Unfulfilled, $orderA->fresh()->shipping_status);

        $this->assertFalse(resolve(CancelOrderWithProviders::class)->hasShipped($orderA->fresh()));
        $this->assertTrue(resolve(CancelCustomerOrder::class)->canCancel($orderA->fresh()));

        $cancelledA = resolve(CancelCustomerOrder::class)->handle($orderA->fresh(), $customer, 'Ganti alamat');

        $this->assertSame(OrderStatus::Cancelled, $cancelledA->status);
        $this->assertSame(PaymentStatus::Voided, $cancelledA->payment_status);
        $this->assertSame(NormalizeShipmentStatus::CANCELLED, $s2->fresh()->status);
        $this->assertSame(12, $product->fresh()->stockInventory($this->fixtures->inventory->id));

        $metaA = json_decode((string) $cancelledA->getAttributes()['metadata'], true);
        $this->assertSame([$s2->id], $metaA['released_shipment_ids'] ?? null);
        $this->assertIsString($metaA['stock_released_at'] ?? null);

        // Part B: the release when all shipments [b1, b2] on a reshipped order are cancelled.
        ['order' => $orderB, 'shipment' => $b1] = $this->fixtures->createOrderWithShipment(
            $customer,
            [
                'number' => 'ORD-F2-ALL-CANCELLED',
                'status' => OrderStatus::Cancelled,
                'payment_status' => PaymentStatus::Voided,
                'shipping_status' => ShippingStatus::Unfulfilled,
                'payment_method_id' => $this->fixtures->paymentMethods['cod']->id,
                'price_amount' => 115000,
            ],
            [
                'driver' => 'manual',
                'carrier_id' => $this->fixtures->carriers['manual']->id,
                'carrier_code' => 'manual',
                'status' => NormalizeShipmentStatus::RETURNED,
                'awb' => 'AWB-F2-B1',
                'tracking_number' => 'AWB-F2-B1',
                'cost' => 15000,
            ],
            null,
            $product,
            $this->fixtures->inventory,
        );
        $product->decreaseStock($this->fixtures->inventory->id, 1);
        $this->assertSame(11, $product->fresh()->stockInventory($this->fixtures->inventory->id));

        // Force order back to Processing briefly so ReshipOrderShipment allows creating b2, then mark both cancelled.
        $orderB->forceFill(['status' => OrderStatus::Processing])->save();
        $b2 = resolve(ReshipOrderShipment::class)->handle($b1->fresh(), $admin);
        $orderB->forceFill(['status' => OrderStatus::Cancelled])->save();
        OrderShipment::query()->whereKey($b1->id)->update(['status' => NormalizeShipmentStatus::CANCELLED]);
        $b2->forceFill(['status' => NormalizeShipmentStatus::CANCELLED])->save();

        resolve(ReturnWithdrawnParcelStock::class)->handle((int) $b2->id);

        $this->assertSame(12, $product->fresh()->stockInventory($this->fixtures->inventory->id));
        $metaB = json_decode((string) $orderB->fresh()->getAttributes()['metadata'], true);
        $this->assertSame([$b2->id], $metaB['released_shipment_ids'] ?? null);
        $this->assertIsString($metaB['stock_released_at'] ?? null);
    }

    public function test_finding_3_superseded_delivery_failed_parcel_cannot_be_tracked_on_web_api_or_cpanel(): void
    {
        $this->applyTier('starter');

        $admin = $this->fixtures->createAdmin();
        $customer = $this->fixtures->createVerifiedCustomer();

        ['order' => $order, 'shipment' => $s1] = $this->fixtures->createOrderWithShipment(
            $customer,
            [
                'number' => 'ORD-F3-DEAD-TRACK',
                'status' => OrderStatus::Processing,
                'payment_status' => PaymentStatus::Paid,
                'shipping_status' => ShippingStatus::Shipped,
                'price_amount' => 112000,
            ],
            [
                'driver' => 'rajaongkir',
                'carrier_id' => $this->fixtures->carriers['jne']->id,
                'carrier_code' => 'jne',
                'carrier_name' => 'JNE Express',
                'service_code' => 'REG',
                'service_name' => 'REG',
                'status' => NormalizeShipmentStatus::DELIVERY_FAILED,
                'awb' => 'AWB-DEAD-F3',
                'tracking_number' => 'AWB-DEAD-F3',
                'cost' => 12000,
            ],
        );

        $s2 = resolve(ReshipOrderShipment::class)->handle($s1->fresh(), $admin);
        $this->assertNull($s2->awb);

        $cards = collect(resolve(OrderShipmentOpsPresenter::class)->shipments($order->fresh()))->keyBy('id');
        $this->assertTrue($cards[$s1->id]['is_superseded']);
        $this->assertFalse($cards[$s1->id]['can_track']);

        $this->webShowOrder($customer, $order->fresh())
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('shipments.0.id', $s1->id)
                ->where('shipments.0.is_superseded', true)
                ->where('shipments.0.can_track', false));

        $this->apiShowOrder($customer, $order->number)
            ->assertOk()
            ->assertJsonPath('data.shipments.0.id', $s1->id)
            ->assertJsonPath('data.shipments.0.is_superseded', true)
            ->assertJsonPath('data.shipments.0.can_track', false);

        $recordedBeforeTrack = count(Http::recorded());

        $this->webTrackShipment($customer, $order->fresh(), $s1->fresh())
            ->assertSessionHasErrors('tracking');

        $this->apiTrackShipment($customer, $order->number, $s1->id)
            ->assertStatus(422)
            ->assertJsonStructure(['message']);

        $this->assertCount($recordedBeforeTrack, Http::recorded());
        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), 'track'));
    }

    public function test_finding_4_mirror_manual_shopper_shipping_targets_pending_sibling_when_returned_sibling_has_awb(): void
    {
        $this->applyTier('keyless');

        $customer = $this->fixtures->createVerifiedCustomer();
        $inv1 = $this->fixtures->inventory;
        $inv2 = $this->fixtures->ensureSecondInventory();

        $p1 = $this->fixtures->createStockedProduct(100000, 10, 500, $inv1);
        $p2 = $this->fixtures->createStockedProduct(150000, 10, 500, $inv2);

        ['order' => $order, 'shipment' => $s1] = $this->fixtures->createOrderWithShipment(
            $customer,
            [
                'number' => 'ORD-F4-MIRROR-SPLIT',
                'status' => OrderStatus::Processing,
                'payment_status' => PaymentStatus::Paid,
                'shipping_status' => ShippingStatus::PartiallyReturned,
                'price_amount' => 280000,
            ],
            [
                'driver' => 'manual',
                'carrier_id' => $this->fixtures->carriers['manual']->id,
                'carrier_code' => 'manual',
                'carrier_name' => 'Kurir Toko',
                'service_code' => 'Reguler',
                'service_name' => 'Reguler',
                'status' => NormalizeShipmentStatus::RETURNED,
                'awb' => 'OLD-AWB-F4',
                'tracking_number' => 'OLD-AWB-F4',
                'cost' => 15000,
            ],
            null,
            $p1,
            $inv1,
        );

        OrderItem::query()->create([
            'order_id' => $order->id,
            'name' => $p2->name,
            'sku' => $p2->sku ?? 'SKU-F4-2',
            'product_type' => $p2->getMorphClass(),
            'product_id' => $p2->id,
            'quantity' => 1,
            'unit_price_amount' => 150000,
        ]);

        $s2 = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $inv2->id,
            'driver' => 'manual',
            'carrier_id' => $this->fixtures->carriers['manual']->id,
            'carrier_code' => 'manual',
            'carrier_name' => 'Kurir Toko',
            'service_code' => 'Reguler',
            'service_name' => 'Reguler',
            'cost' => 15000,
            'currency_code' => 'IDR',
            'status' => NormalizeShipmentStatus::PENDING,
        ]);
        $s2->lines()->create([
            'purchasable_type' => $p2->getMorphClass(),
            'purchasable_id' => $p2->id,
            'qty' => 1,
        ]);

        // Unlabelled local-delivery OrderShipping row (tracking_number = '').
        OrderShipping::query()->create([
            'order_id' => $order->id,
            'carrier_id' => $this->fixtures->carriers['manual']->id,
            'status' => ShipmentStatus::InTransit,
            'tracking_number' => '',
            'tracking_url' => route('account.orders.show', $order),
            'shipped_at' => now(),
        ]);

        $this->assertSame(NormalizeShipmentStatus::RETURNED, $s1->fresh()->status);
        $this->assertSame('OLD-AWB-F4', $s1->fresh()->awb);
        $this->assertSame(NormalizeShipmentStatus::IN_TRANSIT, $s2->fresh()->status);
    }
}
