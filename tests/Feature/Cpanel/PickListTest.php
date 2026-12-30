<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Actions\Orders\RecordOrderRefund;
use App\Actions\Shipping\SyncOrderShippingFromShipments;
use App\Models\OrderShipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShipmentStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\OrderShipping;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A-CP-08: the pick list printed the goods of cancelled and unpaid orders and
 * lumped every warehouse together. It now lists only orders ready to fulfil
 * (OrderPaymentType::canFulfill: paid, or COD placed) and groups the goods by
 * the warehouse holding each live parcel.
 */
final class PickListTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $this->admin = User::factory()->create();
        $this->admin->assignRole(config('shopper.admin.roles.admin'));
    }

    /**
     * @return array<string, array{OrderStatus, PaymentStatus}>
     */
    public static function notReadyOrders(): array
    {
        return [
            'cancelled, never paid' => [OrderStatus::Cancelled, PaymentStatus::Pending],
            'cancelled after payment' => [OrderStatus::Cancelled, PaymentStatus::Paid],
            'transfer awaiting payment' => [OrderStatus::New, PaymentStatus::Pending],
            'already completed' => [OrderStatus::Completed, PaymentStatus::Paid],
        ];
    }

    #[DataProvider('notReadyOrders')]
    public function test_an_order_not_ready_to_fulfil_is_left_out(OrderStatus $status, PaymentStatus $paymentStatus): void
    {
        $order = $this->order('ORD-SKIP', $status, $paymentStatus);
        $this->item($order, 'SKU-SKIP', 3);

        $response = $this->actingAs($this->admin)
            ->get(route('shopper.orders.warehouse.pick-list', ['orders' => (string) $order->id]))
            ->assertOk()
            ->assertDontSee('SKU-SKIP')
            ->assertSee('Tidak dimasukkan karena dibatalkan, sudah selesai, atau belum dibayar: ORD-SKIP');

        $this->assertSame([], $response->viewData('warehouses'));
    }

    public function test_a_placed_cod_order_is_ready_to_pick(): void
    {
        $order = $this->order('ORD-COD', OrderStatus::New, PaymentStatus::Pending, ['payment' => ['payment_type' => 'cod']]);
        $this->item($order, 'SKU-COD', 2);

        $this->actingAs($this->admin)
            ->get(route('shopper.orders.warehouse.pick-list', ['orders' => (string) $order->id]))
            ->assertOk()
            ->assertSee('SKU-COD')
            ->assertDontSee('Tidak dimasukkan');
    }

    public function test_goods_are_listed_under_the_warehouse_holding_each_live_parcel(): void
    {
        $jakarta = Inventory::factory()->create(['name' => 'Gudang Jakarta', 'code' => 'JKT']);
        $surabaya = Inventory::factory()->create(['name' => 'Gudang Surabaya', 'code' => 'SBY']);

        $split = $this->order('ORD-SPLIT', OrderStatus::Processing, PaymentStatus::Paid);
        $shirt = $this->item($split, 'SKU-SHIRT', 3, productId: 11);
        $cap = $this->item($split, 'SKU-CAP', 1, productId: 12);
        $this->item($split, 'SKU-LOOSE', 2, productId: 13);
        $this->parcel($split, $jakarta, [[$shirt, 2]]);
        $this->parcel($split, $surabaya, [[$shirt, 1], [$cap, 1]]);
        $this->parcel($split, $surabaya, [[$cap, 5]], status: 'cancelled');
        $replacement = $this->parcel($split, $jakarta, [[$cap, 1]]);
        $this->parcel($split, $surabaya, [[$cap, 1]], metadata: ['reshipped_to_shipment_id' => $replacement->id]);

        $other = $this->order('ORD-OTHER', OrderStatus::Processing, PaymentStatus::Paid);
        $this->parcel($other, $jakarta, [[$this->item($other, 'SKU-SHIRT', 4, productId: 11), 4]]);

        $response = $this->actingAs($this->admin)
            ->get(route('shopper.orders.warehouse.pick-list', ['orders' => $split->id.','.$other->id]))
            ->assertOk();

        $this->assertSame([
            ['inventory_id' => $jakarta->id, 'name' => 'Gudang Jakarta (JKT)', 'items' => [
                ['name' => 'Barang SKU-SHIRT', 'sku' => 'SKU-SHIRT', 'qty' => 6, 'orders' => ['ORD-SPLIT', 'ORD-OTHER']],
                ['name' => 'Barang SKU-CAP', 'sku' => 'SKU-CAP', 'qty' => 1, 'orders' => ['ORD-SPLIT']],
            ], 'bundles' => []],
            ['inventory_id' => $surabaya->id, 'name' => 'Gudang Surabaya (SBY)', 'items' => [
                ['name' => 'Barang SKU-SHIRT', 'sku' => 'SKU-SHIRT', 'qty' => 1, 'orders' => ['ORD-SPLIT']],
                ['name' => 'Barang SKU-CAP', 'sku' => 'SKU-CAP', 'qty' => 1, 'orders' => ['ORD-SPLIT']],
            ], 'bundles' => []],
            ['inventory_id' => null, 'name' => 'Gudang belum ditentukan', 'items' => [
                ['name' => 'Barang SKU-LOOSE', 'sku' => 'SKU-LOOSE', 'qty' => 2, 'orders' => ['ORD-SPLIT']],
            ], 'bundles' => []],
        ], $response->viewData('warehouses'));
    }

    /**
     * One unit already travels from Jakarta, one still waits in Surabaya: only
     * Surabaya picks, and the travelling unit is not listed as unassigned.
     */
    public function test_a_parcel_the_courier_already_has_is_not_picked_again(): void
    {
        $order = $this->order('ORD-SPLIT', OrderStatus::Processing, PaymentStatus::Paid);
        $shirt = $this->item($order, 'SKU-SHIRT', 2);
        $this->parcel($order, Inventory::factory()->create(['name' => 'Gudang Jakarta']), [[$shirt, 1]], status: 'in_transit');
        $surabaya = Inventory::factory()->create(['name' => 'Gudang Surabaya', 'code' => 'SBY']);
        $this->parcel($order, $surabaya, [[$shirt, 1]]);

        $this->assertSame([
            ['inventory_id' => $surabaya->id, 'name' => 'Gudang Surabaya (SBY)', 'items' => [
                ['name' => 'Barang SKU-SHIRT', 'sku' => 'SKU-SHIRT', 'qty' => 1, 'orders' => ['ORD-SPLIT']],
            ], 'bundles' => []],
        ], $this->pickList($order));
    }

    /**
     * Shopper's manual shipping recorded the parcel as sent (its resi is on a
     * moved shipping row): the goods are gone, whatever the parcel row says.
     */
    public function test_a_parcel_sent_through_manual_shipping_is_not_picked_again(): void
    {
        $order = $this->order('ORD-MANUAL', OrderStatus::Processing, PaymentStatus::Paid);
        $shirt = $this->item($order, 'SKU-SHIRT', 1);
        $this->parcel($order, Inventory::factory()->create(), [[$shirt, 1]]);
        OrderShipping::query()->create(['order_id' => $order->id, 'tracking_number' => 'JNE-1', 'status' => ShipmentStatus::PickedUp, 'shipped_at' => now()]);

        $this->assertSame([], $this->pickList($order));
    }

    /**
     * Marketplace flow: the resi is booked first, the courier collects later.
     * A booked parcel the courier has not collected is still in the warehouse.
     */
    public function test_a_booked_parcel_waiting_for_pickup_is_picked(): void
    {
        $order = $this->order('ORD-BOOKED', OrderStatus::Processing, PaymentStatus::Paid);
        $shirt = $this->item($order, 'SKU-SHIRT', 1);
        $jakarta = Inventory::factory()->create(['name' => 'Gudang Jakarta', 'code' => 'JKT']);
        $this->parcel($order, $jakarta, [[$shirt, 1]], status: 'labeled')->update(['awb' => 'JNE-2']);

        $this->assertSame([
            ['inventory_id' => $jakarta->id, 'name' => 'Gudang Jakarta (JKT)', 'items' => [
                ['name' => 'Barang SKU-SHIRT', 'sku' => 'SKU-SHIRT', 'qty' => 1, 'orders' => ['ORD-BOOKED']],
            ], 'bundles' => []],
        ], $this->pickList($order));
    }

    /**
     * The provider sync mirrors a booked parcel into Shopper as "in transit"
     * under the parcel's own resi. That mirror is not a pickup: the goods stay
     * on the list until the provider reports the courier collected them.
     */
    public function test_a_booked_provider_parcel_stays_on_the_list_until_the_courier_collects_it(): void
    {
        $order = $this->order('ORD-SYNCED', OrderStatus::Processing, PaymentStatus::Paid);
        $shirt = $this->item($order, 'SKU-SHIRT', 1);
        $jakarta = Inventory::factory()->create(['name' => 'Gudang Jakarta', 'code' => 'JKT']);
        $parcel = $this->parcel($order, $jakarta, [[$shirt, 1]], status: 'labeled');
        $parcel->update(['driver' => 'komerce', 'awb' => 'KOM-LABEL-1']);

        resolve(SyncOrderShippingFromShipments::class)->handle($order);

        $this->assertSame(ShipmentStatus::InTransit, OrderShipping::query()->where('order_id', $order->id)->sole()->status);
        $this->assertSame([
            ['inventory_id' => $jakarta->id, 'name' => 'Gudang Jakarta (JKT)', 'items' => [
                ['name' => 'Barang SKU-SHIRT', 'sku' => 'SKU-SHIRT', 'qty' => 1, 'orders' => ['ORD-SYNCED']],
            ], 'bundles' => []],
        ], $this->pickList($order));

        $parcel->update(['status' => 'picked_up']);
        resolve(SyncOrderShippingFromShipments::class)->handle($order);

        $this->assertSame([], $this->pickList($order));
    }

    public function test_unassigned_lines_of_one_product_are_added_up(): void
    {
        $order = $this->order('ORD-TWO-LINES', OrderStatus::Processing, PaymentStatus::Paid);
        $this->item($order, 'SKU-SHIRT', 2);
        $this->item($order, 'SKU-SHIRT', 3);

        $this->assertSame([
            ['inventory_id' => null, 'name' => 'Gudang belum ditentukan', 'items' => [
                ['name' => 'Barang SKU-SHIRT', 'sku' => 'SKU-SHIRT', 'qty' => 5, 'orders' => ['ORD-TWO-LINES']],
            ], 'bundles' => []],
        ], $this->pickList($order));
    }

    /**
     * A legacy order without parcels shipped one line through Shopper: only
     * that line left, the other still waits to be picked.
     */
    public function test_a_legacy_order_still_picks_the_lines_its_shipment_did_not_carry(): void
    {
        $order = $this->order('ORD-PARTIAL', OrderStatus::Processing, PaymentStatus::Paid);
        $gone = $this->item($order, 'SKU-GONE', 1, productId: 21);
        $this->item($order, 'SKU-WAITING', 1, productId: 22);
        $shipping = OrderShipping::query()->create(['order_id' => $order->id, 'tracking_number' => 'JNE-4', 'status' => ShipmentStatus::PickedUp, 'shipped_at' => now()]);
        $gone->update(['order_shipping_id' => $shipping->id]);

        $this->assertSame([
            ['inventory_id' => null, 'name' => 'Gudang belum ditentukan', 'items' => [
                ['name' => 'Barang SKU-WAITING', 'sku' => 'SKU-WAITING', 'qty' => 1, 'orders' => ['ORD-PARTIAL']],
            ], 'bundles' => []],
        ], $this->pickList($order));
    }

    /**
     * An old Shopper shipment under its own resi took one unit; two more of
     * the same product wait in a booked parcel under another resi. Only the
     * unit the shipment carried left: the parcel's own status keeps its two
     * on the list.
     */
    public function test_a_shipment_that_took_one_unit_leaves_another_parcels_units_on_the_list(): void
    {
        $order = $this->order('ORD-MIXED', OrderStatus::Processing, PaymentStatus::Paid);
        $sent = $this->item($order, 'SKU-SHIRT', 1);
        $waiting = $this->item($order, 'SKU-SHIRT', 2);
        $shipping = OrderShipping::query()->create(['order_id' => $order->id, 'tracking_number' => 'JNE-OLD-A', 'status' => ShipmentStatus::PickedUp, 'shipped_at' => now()]);
        $sent->update(['order_shipping_id' => $shipping->id]);
        $jakarta = Inventory::factory()->create(['name' => 'Gudang Jakarta', 'code' => 'JKT']);
        $this->parcel($order, $jakarta, [[$waiting, 2]], status: 'labeled')->update(['awb' => 'JNE-NEW-B']);

        $this->assertSame([
            ['inventory_id' => $jakarta->id, 'name' => 'Gudang Jakarta (JKT)', 'items' => [
                ['name' => 'Barang SKU-SHIRT', 'sku' => 'SKU-SHIRT', 'qty' => 2, 'orders' => ['ORD-MIXED']],
            ], 'bundles' => []],
        ], $this->pickList($order));
    }

    /**
     * Shopper's label form books a resi and leaves the shipment pending until
     * the courier collects it: a booking is not a pickup.
     */
    public function test_a_legacy_order_with_a_label_awaiting_pickup_is_picked(): void
    {
        $order = $this->order('ORD-LABEL', OrderStatus::Processing, PaymentStatus::Paid);
        $item = $this->item($order, 'SKU-LABEL', 1);
        $shipping = OrderShipping::query()->create(['order_id' => $order->id, 'tracking_number' => 'JNE-5', 'status' => ShipmentStatus::Pending]);
        $item->update(['order_shipping_id' => $shipping->id]);

        $this->assertSame([
            ['inventory_id' => null, 'name' => 'Gudang belum ditentukan', 'items' => [
                ['name' => 'Barang SKU-LABEL', 'sku' => 'SKU-LABEL', 'qty' => 1, 'orders' => ['ORD-LABEL']],
            ], 'bundles' => []],
        ], $this->pickList($order));
    }

    public function test_warehouses_with_the_same_name_are_listed_apart(): void
    {
        $order = $this->order('ORD-TWIN', OrderStatus::Processing, PaymentStatus::Paid);
        $shirt = $this->item($order, 'SKU-SHIRT', 2);
        $east = Inventory::factory()->create(['name' => 'Utama', 'code' => 'UTM-TIMUR']);
        $west = Inventory::factory()->create(['name' => 'Utama', 'code' => 'UTM-BARAT']);
        $this->parcel($order, $east, [[$shirt, 1]]);
        $this->parcel($order, $west, [[$shirt, 1]]);

        $this->assertSame(
            [[$east->id, 'Utama (UTM-TIMUR)', 1], [$west->id, 'Utama (UTM-BARAT)', 1]],
            array_map(static fn (array $w): array => [$w['inventory_id'], $w['name'], $w['items'][0]['qty']], $this->pickList($order)),
        );
    }

    public function test_a_legacy_order_already_sent_without_parcel_rows_is_not_picked(): void
    {
        $order = $this->order('ORD-LEGACY', OrderStatus::Processing, PaymentStatus::Paid);
        $this->item($order, 'SKU-OLD', 1);
        OrderShipping::query()->create(['order_id' => $order->id, 'tracking_number' => 'JNE-3', 'shipped_at' => now()]);

        $this->assertSame([], $this->pickList($order));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pickList(Order $order): array
    {
        return $this->actingAs($this->admin)
            ->get(route('shopper.orders.warehouse.pick-list', ['orders' => (string) $order->id]))
            ->assertOk()
            ->viewData('warehouses');
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function order(string $number, OrderStatus $status, PaymentStatus $paymentStatus, array $metadata = []): Order
    {
        return Order::factory()->create([
            'number' => $number,
            'currency_code' => 'IDR',
            'status' => $status,
            'payment_status' => $paymentStatus,
            'payment_method_id' => null,
            'metadata' => $metadata === [] ? null : json_encode($metadata),
        ]);
    }

    private function item(Order $order, string $sku, int $quantity, int $productId = 1): OrderItem
    {
        return OrderItem::query()->create([
            'order_id' => $order->id,
            'name' => 'Barang '.$sku,
            'sku' => $sku,
            'product_type' => 'product',
            'product_id' => $productId,
            'quantity' => $quantity,
            'unit_price_amount' => 50000,
        ]);
    }

    /**
     * @param  list<array{OrderItem, int}>  $lines
     * @param  array<string, mixed>|null  $metadata
     */
    private function parcel(Order $order, Inventory $inventory, array $lines, string $status = 'pending', ?array $metadata = null): OrderShipment
    {
        $shipment = OrderShipment::query()->create([
            'order_id' => $order->id,
            'inventory_id' => $inventory->id,
            'status' => $status,
            'metadata' => $metadata,
        ]);

        foreach ($lines as [$item, $qty]) {
            $shipment->lines()->create([
                'purchasable_type' => $item->product_type,
                'purchasable_id' => $item->product_id,
                'qty' => $qty,
            ]);
        }

        return $shipment;
    }

    public function test_goods_of_a_cancelled_parcel_stand_apart_once_the_order_is_partly_refunded(): void
    {
        Http::preventStrayRequests();
        $order = $this->order('ORD-SPLIT', OrderStatus::Processing, PaymentStatus::Paid);
        $order->forceFill(['price_amount' => 100000, 'customer_id' => User::factory()->create()->id])->save();
        $first = $this->item($order, 'SKU-SHIP', 1, 11);
        $second = $this->item($order, 'SKU-REFUND', 1, 12);
        $this->parcel($order, Inventory::factory()->create(), [[$first, 1]]);
        $this->parcel($order, Inventory::factory()->create(), [[$second, 1]], status: 'cancelled');
        resolve(RecordOrderRefund::class)->handle($order, 50000, 'SKU-REFUND habis', $this->admin, reference: 'TRF-111');
        $this->assertSame(PaymentStatus::PartiallyRefunded, $order->refresh()->payment_status);

        [$pick, $check] = $this->pickList($order);
        $this->assertSame(['SKU-SHIP'], collect($pick['items'])->pluck('sku')->all());
        $this->assertStringContainsString('cek dulu apakah masih dikirim', $check['name']);
        $this->assertSame(['SKU-REFUND'], collect($check['items'])->pluck('sku')->all());
    }
}
