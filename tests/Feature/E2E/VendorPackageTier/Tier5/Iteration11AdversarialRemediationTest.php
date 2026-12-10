<?php

declare(strict_types=1);

namespace Tests\Feature\E2E\VendorPackageTier\Tier5;

use App\Actions\Checkout\FetchDeliveryRates;
use App\Actions\Shipping\NormalizeShipmentStatus;
use App\Actions\Shipping\ReshipOrderShipment;
use App\Actions\Shipping\SyncOrderShippingFromShipments;
use App\Actions\Warehouse\OverrideAllocation;
use App\Integrations\Komerce\Services\KomerceDeliveryFulfillment;
use App\Models\OrderShipment;
use App\Models\OrderShipmentLine;
use App\Shipping\ShipmentMetadata;
use App\Support\OrderShipmentOpsPresenter;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Shopper\Core\Enum\FulfillmentStatus;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShipmentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\OrderShipping;
use Tests\Feature\E2E\VendorPackageTier\Support\VendorPackageTierTestCase;

final class Iteration11AdversarialRemediationTest extends VendorPackageTierTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireModules('Komerce');
    }

    public function test_bug_1_reship_order_shipment_blocks_duplicate_reship_and_allows_retry_if_replacement_cancelled(): void
    {
        $this->applyTier('komship');

        $admin = $this->fixtures->createAdmin();
        $customer = $this->fixtures->createVerifiedCustomer();

        foreach ([NormalizeShipmentStatus::RETURNED, NormalizeShipmentStatus::DELIVERY_FAILED] as $initialStatus) {
            ['order' => $order, 'shipment' => $s1] = $this->fixtures->createOrderWithShipment(
                $customer,
                [
                    'number' => 'ORD-DUP-RESHIP-'.strtoupper($initialStatus),
                    'status' => OrderStatus::Processing,
                    'payment_status' => PaymentStatus::Paid,
                    'shipping_status' => ShippingStatus::Shipped,
                ],
                [
                    'driver' => 'komerce',
                    'status' => $initialStatus,
                    'awb' => 'OLD-AWB-'.$initialStatus,
                    'tracking_number' => 'OLD-AWB-'.$initialStatus,
                    'cost' => 12000,
                ],
            );

            $s2 = resolve(ReshipOrderShipment::class)->handle($s1->fresh(), $admin);
            $this->assertSame(2, OrderShipment::query()->where('order_id', $order->id)->count());
            $this->assertSame($s2->id, data_get($s1->fresh()->metadata, ShipmentMetadata::RESHIPPED_TO_SHIPMENT_ID));

            $presenter = resolve(OrderShipmentOpsPresenter::class);
            $cards = collect($presenter->shipments($order->fresh()))->keyBy('id');
            $this->assertFalse($cards[$s1->id]['can_reship']);

            try {
                resolve(ReshipOrderShipment::class)->handle($s1->fresh(), $admin);
                $this->fail('Expected duplicate reship to throw RuntimeException.');
            } catch (RuntimeException $e) {
                $this->assertSame('Pengiriman ini sudah memiliki pengiriman ulang.', $e->getMessage());
            }

            $this->assertSame(2, OrderShipment::query()->where('order_id', $order->id)->count());
            $this->assertSame($s2->id, data_get($s1->fresh()->metadata, ShipmentMetadata::RESHIPPED_TO_SHIPMENT_ID));

            // Cpanel livewire cards must catch RuntimeException cleanly into UI error/notification state.
            $this->cpanelOrderShipping($admin, $order->fresh())
                ->call('reshipShipment', $s1->id)
                ->assertSet('overrideError', 'Pengiriman ini sudah memiliki pengiriman ulang.');

            $this->cpanelOrderFulfillment($admin, $order->fresh())
                ->call('reshipShipment', $s1->id)
                ->assertNotified('Gagal membuat pengiriman ulang.');

            // Cancelling the replacement shipment unlocks reshipping the original shipment again.
            $s2->forceFill(['status' => NormalizeShipmentStatus::CANCELLED])->save();

            $cardsAfterCancel = collect($presenter->shipments($order->fresh()))->keyBy('id');
            $this->assertTrue($cardsAfterCancel[$s1->id]['can_reship']);

            $s3 = resolve(ReshipOrderShipment::class)->handle($s1->fresh(), $admin);
            $this->assertSame(3, OrderShipment::query()->where('order_id', $order->id)->count());
            $this->assertSame($s3->id, data_get($s1->fresh()->metadata, ShipmentMetadata::RESHIPPED_TO_SHIPMENT_ID));
        }
    }

    public function test_bug_2_sync_order_shipping_releases_superseded_bindings_and_rebinds_delivered_reship(): void
    {
        $this->applyTier('komship');

        $admin = $this->fixtures->createAdmin();
        $customer = $this->fixtures->createVerifiedCustomer();

        ['order' => $order, 'shipment' => $s1] = $this->fixtures->createOrderWithShipment(
            $customer,
            [
                'number' => 'ORD-BUG2-REBIND',
                'status' => OrderStatus::Processing,
                'payment_status' => PaymentStatus::Paid,
                'shipping_status' => ShippingStatus::Shipped,
                'price_amount' => 112000,
            ],
            [
                'driver' => 'komerce',
                'status' => NormalizeShipmentStatus::RETURNED,
                'awb' => 'AWB-SB1',
                'tracking_number' => 'AWB-SB1',
                'cost' => 12000,
            ],
        );

        resolve(SyncOrderShippingFromShipments::class)->handle($order->fresh());

        $firstShipping = OrderShipping::query()
            ->where('order_id', $order->id)
            ->where('tracking_number', 'AWB-SB1')
            ->sole();

        $item = OrderItem::query()->where('order_id', $order->id)->sole();
        $this->assertSame($firstShipping->id, $item->order_shipping_id);
        $this->assertSame(FulfillmentStatus::Cancelled, $item->fulfillment_status);

        // Reship releases the superseded binding so the replacement parcel can claim the item.
        $s2 = resolve(ReshipOrderShipment::class)->handle($s1->fresh(), $admin);

        $item->refresh();
        $this->assertNull($item->order_shipping_id);
        $this->assertSame(FulfillmentStatus::Pending, $item->fulfillment_status);

        $s2->forceFill([
            'awb' => 'AWB-SB2',
            'tracking_number' => 'AWB-SB2',
            'status' => NormalizeShipmentStatus::DELIVERED,
        ])->save();

        resolve(SyncOrderShippingFromShipments::class)->handle($order->fresh());

        $secondShipping = OrderShipping::query()
            ->where('order_id', $order->id)
            ->where('tracking_number', 'AWB-SB2')
            ->sole();

        $item->refresh();
        $this->assertSame($secondShipping->id, $item->order_shipping_id);
        $this->assertSame(FulfillmentStatus::Delivered, $item->fulfillment_status);
        $this->assertSame(ShippingStatus::Delivered, $order->fresh()->shipping_status);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);

        // Split-warehouse single-OrderItem guard: releasing a superseded sibling's OrderShipping
        // must not unset the OrderItem binding already held by another active sibling's OrderShipping.
        $secondInventory = $this->fixtures->ensureSecondInventory();
        $splitProduct = $this->fixtures->createStockedProduct(100000, 10, 500, $this->fixtures->inventory);
        $splitProduct->mutateStock($secondInventory->id, 10);

        ['order' => $splitOrder, 'shipment' => $splitS1] = $this->fixtures->createOrderWithShipment(
            $customer,
            [
                'number' => 'ORD-BUG2-SPLIT-SKU',
                'status' => OrderStatus::Processing,
                'payment_status' => PaymentStatus::Paid,
                'shipping_status' => ShippingStatus::Shipped,
                'price_amount' => 224000,
            ],
            [
                'driver' => 'komerce',
                'status' => NormalizeShipmentStatus::DELIVERED,
                'awb' => 'AWB-SPLIT-1',
                'tracking_number' => 'AWB-SPLIT-1',
                'cost' => 12000,
            ],
            null,
            $splitProduct,
            $this->fixtures->inventory,
        );

        OrderItem::query()->where('order_id', $splitOrder->id)->update(['quantity' => 2]);

        $splitS2 = OrderShipment::query()->create([
            'order_id' => $splitOrder->id,
            'inventory_id' => $secondInventory->id,
            'driver' => 'komerce',
            'carrier_id' => $this->fixtures->carriers['jne']->id,
            'carrier_code' => 'jne',
            'carrier_name' => 'JNE Express',
            'service_code' => 'JNEFlat',
            'service_name' => 'JNEFlat',
            'cost' => 12000,
            'currency_code' => 'IDR',
            'status' => NormalizeShipmentStatus::RETURNED,
            'awb' => 'AWB-SPLIT-2',
            'tracking_number' => 'AWB-SPLIT-2',
        ]);
        $splitS2->lines()->create([
            'purchasable_type' => $splitProduct->getMorphClass(),
            'purchasable_id' => $splitProduct->id,
            'qty' => 1,
        ]);

        resolve(SyncOrderShippingFromShipments::class)->handle($splitOrder->fresh());

        $splitShipping1 = OrderShipping::query()
            ->where('order_id', $splitOrder->id)
            ->where('tracking_number', 'AWB-SPLIT-1')
            ->sole();
        $splitItem = OrderItem::query()->where('order_id', $splitOrder->id)->sole();
        $this->assertSame($splitShipping1->id, $splitItem->order_shipping_id);
        $this->assertSame(FulfillmentStatus::Delivered, $splitItem->fulfillment_status);

        // Reshipping splitS2 (which holds OrderShipping AWB-SPLIT-2) must leave splitItem bound to splitShipping1.
        resolve(ReshipOrderShipment::class)->handle($splitS2->fresh(), $admin);

        $splitItem->refresh();
        $this->assertSame($splitShipping1->id, $splitItem->order_shipping_id);
        $this->assertSame(FulfillmentStatus::Delivered, $splitItem->fulfillment_status);
        $this->assertSame(ShippingStatus::PartiallyDelivered, $splitOrder->fresh()->shipping_status);
        $this->assertNotSame($splitS1->id, $splitS2->id);
    }

    public function test_bug_3_mirror_manual_shopper_shipping_targets_active_replacement_not_superseded_delivery_failed(): void
    {
        $this->applyTier('starter');

        $admin = $this->fixtures->createAdmin();
        $customer = $this->fixtures->createVerifiedCustomer();

        ['order' => $order, 'shipment' => $s8orig] = $this->fixtures->createOrderWithShipment(
            $customer,
            [
                'number' => 'ORD-BUG3-MANUAL',
                'status' => OrderStatus::Processing,
                'payment_status' => PaymentStatus::Paid,
                'shipping_status' => ShippingStatus::Unfulfilled,
                'price_amount' => 115000,
            ],
            [
                'driver' => 'manual',
                'carrier_id' => $this->fixtures->carriers['manual']->id,
                'carrier_code' => 'manual',
                'carrier_name' => 'Kurir Toko',
                'service_code' => 'Reguler',
                'service_name' => 'Reguler',
                'status' => NormalizeShipmentStatus::DELIVERY_FAILED,
                'awb' => null,
                'tracking_number' => null,
                'cost' => 15000,
                'metadata' => [],
            ],
        );

        $s8reship = resolve(ReshipOrderShipment::class)->handle($s8orig->fresh(), $admin);
        $this->assertNull($s8reship->awb);

        // Creating a manual OrderShipping row triggers MirrorManualShopperShipping observer.
        OrderShipping::query()->create([
            'order_id' => $order->id,
            'carrier_id' => $this->fixtures->carriers['manual']->id,
            'status' => ShipmentStatus::Pending,
            'tracking_number' => 'MAN-NEW-8',
            'tracking_url' => route('account.orders.show', $order),
            'shipped_at' => now(),
        ]);

        $this->assertNull($s8orig->fresh()->awb);
        $this->assertNull($s8orig->fresh()->tracking_number);
        $this->assertSame(NormalizeShipmentStatus::DELIVERY_FAILED, $s8orig->fresh()->status);

        $this->assertSame('MAN-NEW-8', $s8reship->fresh()->awb);
        $this->assertSame('MAN-NEW-8', $s8reship->fresh()->tracking_number);
        $this->assertSame(NormalizeShipmentStatus::LABELED, $s8reship->fresh()->status);
    }

    public function test_bug_4_allocate_cod_amounts_inherits_origin_cost_on_split_warehouse_reship(): void
    {
        $this->applyTier('keyless');

        $admin = $this->fixtures->createAdmin();
        $customer = $this->fixtures->createVerifiedCustomer();
        $secondInventory = $this->fixtures->ensureSecondInventory();

        $p1 = $this->fixtures->createStockedProduct(100000, 10, 500, $this->fixtures->inventory);
        $p2 = $this->fixtures->createStockedProduct(200000, 10, 500, $secondInventory);

        ['order' => $order, 'shipment' => $s1] = $this->fixtures->createOrderWithShipment(
            $customer,
            [
                'number' => 'ORD-BUG4-COD-SPLIT',
                'status' => OrderStatus::Processing,
                'payment_status' => PaymentStatus::Pending,
                'shipping_status' => ShippingStatus::PartiallyReturned,
                'payment_method_id' => $this->fixtures->paymentMethods['cod']->id,
                'shipping_option_id' => null,
                'price_amount' => 324000,
                'metadata' => [],
            ],
            [
                'driver' => 'manual',
                'carrier_id' => $this->fixtures->carriers['manual']->id,
                'carrier_code' => 'manual',
                'status' => NormalizeShipmentStatus::RETURNED,
                'awb' => 'COD-W1-1',
                'tracking_number' => 'COD-W1-1',
                'cost' => 12000,
                'metadata' => [],
            ],
            null,
            $p1,
            $this->fixtures->inventory,
        );

        OrderItem::query()->create([
            'order_id' => $order->id,
            'name' => $p2->name,
            'sku' => $p2->sku ?? 'SKU-COD-2',
            'product_type' => $p2->getMorphClass(),
            'product_id' => $p2->id,
            'quantity' => 1,
            'unit_price_amount' => 200000,
        ]);

        $s2 = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $secondInventory->id,
            'driver' => 'manual',
            'carrier_id' => $this->fixtures->carriers['manual']->id,
            'carrier_code' => 'manual',
            'service_code' => 'Reguler',
            'cost' => 12000,
            'currency_code' => 'IDR',
            'status' => NormalizeShipmentStatus::PENDING,
        ]);
        $s2->lines()->create([
            'purchasable_type' => $p2->getMorphClass(),
            'purchasable_id' => $p2->id,
            'qty' => 1,
        ]);

        // 1-hop reship of parcel 1 (cost = 0 must inherit 12000 for COD weighting).
        $s3 = resolve(ReshipOrderShipment::class)->handle($s1->fresh(), $admin);
        $this->assertSame(0, $s3->cost);

        $presenter = resolve(OrderShipmentOpsPresenter::class);
        $allocated = $presenter->allocateCodAmounts($order->fresh());

        $this->assertSame(0, $allocated[$s1->id]);
        $this->assertSame(112000, $allocated[$s3->id]);
        $this->assertSame(212000, $allocated[$s2->id]);
        $this->assertSame(324000, array_sum($allocated));

        // 2-hop reship chain: s3 fails -> reshipped to s4 (cost = 0 must still resolve 12000 from s1).
        $s3->forceFill(['status' => NormalizeShipmentStatus::DELIVERY_FAILED])->save();
        $s4 = resolve(ReshipOrderShipment::class)->handle($s3->fresh(), $admin);

        $allocated2Hop = $presenter->allocateCodAmounts($order->fresh());
        $this->assertSame(0, $allocated2Hop[$s1->id]);
        $this->assertSame(0, $allocated2Hop[$s3->id]);
        $this->assertSame(112000, $allocated2Hop[$s4->id]);
        $this->assertSame(212000, $allocated2Hop[$s2->id]);
        $this->assertSame(324000, array_sum($allocated2Hop));
    }

    public function test_bug_5_override_allocation_ignores_superseded_returned_shipment_in_destination_inventory(): void
    {
        $this->applyTier('komship');

        $admin = $this->fixtures->createAdmin();
        $customer = $this->fixtures->createVerifiedCustomer();
        $inv1 = $this->fixtures->inventory;
        $inv2 = $this->fixtures->ensureSecondInventory();

        $p1 = $this->fixtures->createStockedProduct(100000, 1, 500, $inv2);
        $p2 = $this->fixtures->createStockedProduct(150000, 5, 500, $inv1);
        $p2->mutateStock($inv2->id, 5);

        ['order' => $order, 'shipment' => $dS1] = $this->fixtures->createOrderWithShipment(
            $customer,
            [
                'number' => 'ORD-BUG5-OVERRIDE',
                'status' => OrderStatus::Processing,
                'payment_status' => PaymentStatus::Paid,
                'shipping_status' => ShippingStatus::PartiallyReturned,
                'price_amount' => 274000,
            ],
            [
                'driver' => 'komerce',
                'status' => NormalizeShipmentStatus::RETURNED,
                'awb' => 'AWB-D1',
                'tracking_number' => 'AWB-D1',
                'external_reference' => 'KOM-D1',
                'cost' => 12000,
            ],
            null,
            $p1,
            $inv2,
        );

        OrderItem::query()->create([
            'order_id' => $order->id,
            'name' => $p2->name,
            'sku' => $p2->sku ?? 'SKU-OVR-2',
            'product_type' => $p2->getMorphClass(),
            'product_id' => $p2->id,
            'quantity' => 1,
            'unit_price_amount' => 150000,
        ]);

        // Active pending reship at inv2 (created before dS2 or after, id=2).
        $dS1Reship = resolve(ReshipOrderShipment::class)->handle($dS1->fresh(), $admin);
        $this->assertSame($inv2->id, $dS1Reship->inventory_id);
        $this->assertSame(NormalizeShipmentStatus::PENDING, $dS1Reship->status);

        // Active pending shipment at inv1 holding p2.
        $dS2 = OrderShipment::query()->create([
            'order_id' => $order->id,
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
        $dS2Line = $dS2->lines()->create([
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
                    'amount' => 18000,
                    'cost' => 18000,
                    'currency_code' => 'IDR',
                ]];
            }
        });

        $plan = resolve(OverrideAllocation::class)->handle($order->fresh(), [[
            'shipment_line_id' => $dS2Line->id,
            'purchasable_type' => $p2->getMorphClass(),
            'purchasable_id' => $p2->id,
            'qty' => 1,
            'from_inventory_id' => $inv1->id,
            'to_inventory_id' => $inv2->id,
        ]], $admin, 'Consolidate to Bandung');

        // Superseded dS1 remains untouched; dS2 was emptied & removed; dS1Reship absorbed p2.
        $this->assertNull(OrderShipment::query()->find($dS2->id));
        $this->assertSame('AWB-D1', $dS1->fresh()->awb);
        $this->assertSame(NormalizeShipmentStatus::RETURNED, $dS1->fresh()->status);

        $reshipLines = OrderShipmentLine::query()
            ->where('order_shipment_id', $dS1Reship->id)
            ->orderBy('purchasable_id')
            ->get();
        $this->assertCount(2, $reshipLines);
        $this->assertSame([$p1->id, $p2->id], $reshipLines->pluck('purchasable_id')->all());

        // Returned AllocationPlan excludes superseded dS1 (no double-counting).
        $this->assertCount(1, $plan->shipments);
        $this->assertSame($inv2->id, $plan->shipments[0]->inventory_id);
        $this->assertCount(2, $plan->shipments[0]->lines);

        Http::assertNothingSent();
    }

    public function test_bug_6_komerce_delivery_fulfillment_fails_closed_on_reship_cycle_and_allows_genuine_zero_cost_root(): void
    {
        $this->applyTier('komship');

        $customer = $this->fixtures->createVerifiedCustomer();
        $fulfillment = resolve(KomerceDeliveryFulfillment::class);

        $rateMeta = [
            'provider' => 'shipping_delivery',
            'shipping_name' => 'JNE',
            'service_name' => 'REG',
            'shipping_cost' => 25000,
            'shipping_cashback' => 0,
            'service_fee' => 0,
            'additional_cost' => 0,
            'grandtotal' => 125000,
        ];

        // 1. 2-node reship_of_shipment_id cycle (cyA <-> cyB, both cost = 0) must fail closed.
        ['order' => $orderCycle, 'shipment' => $cyA, 'product' => $product] = $this->fixtures->createOrderWithShipment(
            $customer,
            [
                'number' => 'ORD-BUG6-CYCLE',
                'status' => OrderStatus::Processing,
                'payment_status' => PaymentStatus::Paid,
                'shipping_status' => ShippingStatus::Unfulfilled,
                'price_amount' => 125000,
            ],
            [
                'driver' => 'komerce',
                'cost' => 0,
                'status' => NormalizeShipmentStatus::PENDING,
                'metadata' => ['rate' => $rateMeta],
            ],
        );

        $cyB = OrderShipment::query()->create([
            'order_id' => $orderCycle->id,
            'inventory_id' => $this->fixtures->inventory->id,
            'driver' => 'komerce',
            'carrier_id' => $this->fixtures->carriers['jne']->id,
            'carrier_code' => 'jne',
            'carrier_name' => 'JNE Express',
            'service_code' => 'REG',
            'service_name' => 'REG',
            'cost' => 0,
            'currency_code' => 'IDR',
            'status' => NormalizeShipmentStatus::RETURNED,
            'metadata' => [
                'rate' => $rateMeta,
                ShipmentMetadata::RESHIP_OF_SHIPMENT_ID => $cyA->id,
            ],
        ]);
        $cyB->lines()->create([
            'purchasable_type' => $product->getMorphClass(),
            'purchasable_id' => $product->id,
            'qty' => 1,
        ]);

        $cyA->forceFill([
            'metadata' => [
                'rate' => $rateMeta,
                ShipmentMetadata::RESHIP_OF_SHIPMENT_ID => $cyB->id,
            ],
        ])->save();

        try {
            $fulfillment->storeOrderPayload($cyA->fresh(['order.shippingAddress', 'order.items', 'order.customer', 'inventory', 'lines.purchasable']));
            $this->fail('Expected 2-node reship cycle to fail closed.');
        } catch (RuntimeException $e) {
            $this->assertSame('Shipment cost does not match the persisted Shipping Delivery rate.', $e->getMessage());
        }

        // 2. Self-cycle (cyA -> cyA) must also fail closed.
        $cyA->forceFill([
            'metadata' => [
                'rate' => $rateMeta,
                ShipmentMetadata::RESHIP_OF_SHIPMENT_ID => $cyA->id,
            ],
        ])->save();

        try {
            $fulfillment->storeOrderPayload($cyA->fresh(['order.shippingAddress', 'order.items', 'order.customer', 'inventory', 'lines.purchasable']));
            $this->fail('Expected self-cycle reship to fail closed.');
        } catch (RuntimeException $e) {
            $this->assertSame('Shipment cost does not match the persisted Shipping Delivery rate.', $e->getMessage());
        }

        // 3. Genuine free-shipping non-reship root (cost = 0, no reship_of_shipment_id) -> reship (cost = 0) still passes.
        ['order' => $freeOrder, 'shipment' => $freeRoot] = $this->fixtures->createOrderWithShipment(
            $customer,
            [
                'number' => 'ORD-BUG6-FREE-ROOT',
                'status' => OrderStatus::Processing,
                'payment_status' => PaymentStatus::Paid,
                'shipping_status' => ShippingStatus::Returned,
                'price_amount' => 100000,
            ],
            [
                'driver' => 'komerce',
                'cost' => 0,
                'status' => NormalizeShipmentStatus::RETURNED,
                'metadata' => ['rate' => $rateMeta],
            ],
        );

        $freeReship = resolve(ReshipOrderShipment::class)->handle($freeRoot->fresh(), $this->fixtures->createAdmin());
        $payload = $fulfillment->storeOrderPayload(
            $freeReship->fresh(['order.shippingAddress', 'order.items', 'order.customer', 'inventory', 'lines.purchasable']),
        );

        $this->assertSame(25000, $payload['shipping_cost']);
        $this->assertSame($freeOrder->id, $freeReship->order_id);
    }
}
