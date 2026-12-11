<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Livewire\Shopper\OrderSummary;
use App\Models\OrderShipment;
use App\Models\User;
use App\Support\FinanceReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A-CP-07: gross profit is what the goods earned. The buyer pays the shipping
 * fee for the courier and the PPN for the state; the report counted both as
 * profit. Goods Rp100.000 excl. PPN at HPP Rp60.000 + ongkir Rp15.000 + PPN
 * Rp11.000 = Rp126.000 paid: profit Rp40.000, margin 40 %, not Rp66.000
 * (52,4 %).
 */
final class MarginReportTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{int, bool}> */
    public static function orders(): array
    {
        return [
            'PPN added to the price' => [100000, true],
            'PPN inside the price' => [111000, true],
            'PPN inside the price, no parcel rows' => [111000, false],
        ];
    }

    #[DataProvider('orders')]
    public function test_gross_profit_leaves_out_shipping_and_ppn(int $unitPrice, bool $parcelRow): void
    {
        $order = $this->paidOrder($unitPrice, $parcelRow);

        $report = resolve(FinanceReportService::class)->profitAndMargin(now()->subDay(), now());

        $expected = [
            'gross' => 126000,
            'shipping' => 15000,
            'ppn' => 11000,
            'net_revenue' => 126000,
            'item_revenue' => 100000,
            'cogs' => 60000,
            'gross_profit' => 40000,
            'margin_pct' => 40.0,
        ];
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $report['summary'][$key], "summary {$key}");
            $this->assertSame($value, $report['rows'][0][$key], "row {$key}");
        }

        $this->assertSame(40000, resolve(FinanceReportService::class)->promoRoi(now()->subDay(), now())['summary']['net_margin']);

        Livewire::actingAs($this->admin())
            ->test(OrderSummary::class, ['order' => $order])
            ->assertViewHas('itemRevenue', 100000)
            ->assertViewHas('grossProfit', 40000);
    }

    public function test_margin_page_shows_shipping_and_ppn_apart_from_profit(): void
    {
        $order = $this->paidOrder(100000, true);

        $this->actingAs($this->admin())
            ->get(route('shopper.reports.finance'))
            ->assertOk()
            ->assertSeeInOrder([$order->number, 'Rp 126.000', 'Rp 15.000', 'Rp 11.000', 'Rp 60.000', 'Rp 40.000', '40%'])
            ->assertDontSee('Rp 66.000');
    }

    private function paidOrder(int $unitPrice, bool $parcelRow): Order
    {
        $order = Order::factory()->create([
            'number' => 'ORD-MRG-'.uniqid(),
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'price_amount' => 126000,
            'tax_amount' => 11000,
            'discount_id' => Discount::factory()->create()->id,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'paid_at' => now(),
        ]);
        OrderItem::query()->create([
            'order_id' => $order->id,
            'name' => 'Kemeja',
            'sku' => 'KMJ-01',
            'product_type' => 'product',
            'product_id' => 1,
            'quantity' => 1,
            'unit_price_amount' => $unitPrice,
            'unit_cost_amount' => 60000,
        ]);

        if ($parcelRow) {
            OrderShipment::query()->create([
                'order_id' => $order->id,
                'inventory_id' => Inventory::factory()->create()->id,
                'carrier_name' => 'JNE',
                'cost' => 15000,
                'status' => 'pending',
            ]);
        }

        return $order;
    }

    private function admin(): User
    {
        $this->configureShopperCpanel();
        $admin = User::factory()->create();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $admin->assignRole(config('shopper.admin.roles.admin'));

        return $admin;
    }
}
