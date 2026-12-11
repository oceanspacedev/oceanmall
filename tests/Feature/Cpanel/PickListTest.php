<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\OrderShipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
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
        $jakarta = Inventory::factory()->create(['name' => 'Gudang Jakarta']);
        $surabaya = Inventory::factory()->create(['name' => 'Gudang Surabaya']);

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
            ['name' => 'Gudang Jakarta', 'items' => [
                ['name' => 'Barang SKU-SHIRT', 'sku' => 'SKU-SHIRT', 'qty' => 6, 'orders' => ['ORD-SPLIT', 'ORD-OTHER']],
                ['name' => 'Barang SKU-CAP', 'sku' => 'SKU-CAP', 'qty' => 1, 'orders' => ['ORD-SPLIT']],
            ]],
            ['name' => 'Gudang Surabaya', 'items' => [
                ['name' => 'Barang SKU-SHIRT', 'sku' => 'SKU-SHIRT', 'qty' => 1, 'orders' => ['ORD-SPLIT']],
                ['name' => 'Barang SKU-CAP', 'sku' => 'SKU-CAP', 'qty' => 1, 'orders' => ['ORD-SPLIT']],
            ]],
            ['name' => 'Gudang belum ditentukan', 'items' => [
                ['name' => 'Barang SKU-LOOSE', 'sku' => 'SKU-LOOSE', 'qty' => 2, 'orders' => ['ORD-SPLIT']],
            ]],
        ], $response->viewData('warehouses'));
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
}
