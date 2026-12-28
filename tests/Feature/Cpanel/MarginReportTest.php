<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Actions\Cpanel\ProcessReturnRequest;
use App\Actions\CreateOrder;
use App\DTO\AllocationPlan;
use App\DTO\ShipmentDraft;
use App\Livewire\Shopper\OrderSummary;
use App\Livewire\Shopper\Pages\FinanceReports;
use App\Models\OrderShipment;
use App\Models\Price;
use App\Models\Product;
use App\Models\User;
use App\Support\FinanceReportService;
use App\Support\OrderTotalSplit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Cart\Models\Cart;
use Shopper\Core\Enum\OrderRefundStatus;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\CarrierOption;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Currency;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\OrderRefund;
use Shopper\Core\Models\OrderTaxLine;
use Shopper\Core\Models\PaymentMethod;
use Shopper\Core\Models\TaxZone;
use Shopper\Core\Models\Zone;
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

    /** @return array<string, array{int, bool, bool|null}> */
    public static function orders(): array
    {
        return [
            'PPN added to the price' => [100000, true, null],
            'PPN added to the price, recorded at checkout' => [100000, false, false],
            'PPN inside the price' => [111000, true, null],
            'PPN inside the price, recorded at checkout' => [111000, false, true],
        ];
    }

    #[DataProvider('orders')]
    public function test_gross_profit_leaves_out_shipping_and_ppn(int $unitPrice, bool $parcelRow, ?bool $checkoutTaxInclusive): void
    {
        $order = $this->paidOrder($unitPrice, $parcelRow, checkoutTaxInclusive: $checkoutTaxInclusive);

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
            ->assertSeeInOrder([$order->number, 'Rp 126.000', 'Rp 15.000', 'Rp 11.000', 'Rp 60.000', 'Rp 40.000', '40,0%'])
            ->assertDontSee('Rp 66.000');
    }

    /** @return array<string, array{int, int}> */
    public static function courierPriceChanges(): array
    {
        return [
            'zone rate raised after payment' => [15000, 25000],
            'free shipping, zone rate set later' => [0, 15000],
        ];
    }

    /**
     * The freight is what the buyer paid at checkout, kept in the order's
     * total; today's courier price does not move a past order's profit.
     */
    #[DataProvider('courierPriceChanges')]
    public function test_gross_profit_keeps_the_freight_the_buyer_paid(int $freightPaid, int $rateToday): void
    {
        $option = CarrierOption::factory()->create(['price' => $freightPaid]);
        $order = $this->paidOrder(100000, true, freight: $freightPaid);
        $order->update(['shipping_option_id' => $option->id]);
        $option->update(['price' => $rateToday]);

        $row = resolve(FinanceReportService::class)->profitAndMargin(now()->subDay(), now())['rows'][0];

        $this->assertSame([$freightPaid, 100000, 40000], [$row['shipping'], $row['item_revenue'], $row['gross_profit']]);
        Livewire::actingAs($this->admin())
            ->test(OrderSummary::class, ['order' => $order->fresh()])
            ->assertViewHas('shippingPrice', $freightPaid)
            ->assertViewHas('grossProfit', 40000);
    }

    /**
     * Goods a return put back into stock were not sold after all: they cost
     * the order nothing. Before, a refunded and restocked order showed its
     * whole cost of goods as a loss.
     */
    public function test_goods_a_return_put_back_into_stock_are_not_booked_as_sold(): void
    {
        $order = $this->paidOrder(50000, true, checkoutTaxInclusive: false);
        $order->update(['shipping_status' => ShippingStatus::Delivered]);
        $order->items()->first()->update(['quantity' => 2, 'unit_cost_amount' => 30000]);
        $product = Product::factory()->standard()->create();
        $order->items()->first()->update(['product_id' => $product->id, 'product_type' => $product->getMorphClass()]);

        $product->mutateStock(Inventory::query()->firstOrFail()->id, 1, 1, ProcessReturnRequest::RESTOCK_EVENT, 'Restock retur', $this->admin()->id, $order);

        $row = resolve(FinanceReportService::class)->profitAndMargin(now()->subDay(), now())['rows'][0];
        $this->assertSame([30000, 70000], [$row['cogs'], $row['gross_profit']], 'One of the two units stayed sold.');
        $this->assertSame(30000, FinanceReportService::costOfGoods($order->fresh()));

        // The line may name the product by its class, the stock history by its alias.
        $order->items()->first()->update(['product_type' => Product::class]);
        $this->assertSame(30000, FinanceReportService::costOfGoods($order->fresh()));
    }

    /**
     * A refund ticket still awaiting payout is not money returned yet: the
     * order page counts refunds the way the report does.
     */
    public function test_order_summary_does_not_count_an_awaiting_refund_ticket(): void
    {
        $order = $this->paidOrder(100000, true);
        OrderRefund::query()->create([
            'order_id' => $order->id,
            'amount' => 50000,
            'currency' => 'IDR',
            'status' => OrderRefundStatus::Awaiting,
            'reason' => 'Pesanan dibatalkan setelah dibayar',
        ]);

        $this->assertSame(0, resolve(FinanceReportService::class)->profitAndMargin(now()->subDay(), now())['rows'][0]['refunds']);
        Livewire::actingAs($this->admin())
            ->test(OrderSummary::class, ['order' => $order])
            ->assertViewHas('refundedTotal', 0)
            ->assertViewHas('itemRevenue', 100000)
            ->assertViewHas('grossProfit', 40000);
    }

    /**
     * Money sent back comes out of the goods first, the goods and the PPN
     * inside them in proportion, and only what exceeds the goods out of the
     * freight. Rp793.500 paid (Rp21.800 freight, Rp76.475 PPN inside the
     * prices), Rp193.900 back: Rp19.215 of it was PPN. A fully refunded
     * order kept nothing. What the order kept is its freight, PPN and goods
     * revenue to the rupiah.
     */
    public function test_a_refund_comes_out_of_the_goods_and_their_ppn_before_the_freight(): void
    {
        $partly = $this->refundedOrder(193900);
        $fully = $this->refundedOrder(793500);
        $finance = resolve(FinanceReportService::class);

        $report = $finance->profitAndMargin(now()->subDay(), now());

        $rows = array_column($report['rows'], null, 'order_id');
        $this->assertSame([21800, 57260, 520540, 599600], [$rows[$partly->id]['shipping'], $rows[$partly->id]['ppn'], $rows[$partly->id]['item_revenue'], $rows[$partly->id]['net_revenue']]);
        $this->assertSame([0, 0, 0, 0], [$rows[$fully->id]['shipping'], $rows[$fully->id]['ppn'], $rows[$fully->id]['item_revenue'], $rows[$fully->id]['net_revenue']]);
        foreach ([...$report['rows'], $report['summary']] as $row) {
            $this->assertSame($row['net_revenue'], $row['shipping'] + $row['ppn'] + $row['item_revenue']);
        }
        $this->assertSame(520540 - 60000 - 60000, $finance->promoRoi(now()->subDay(), now())['summary']['net_margin']);
        Livewire::actingAs($this->admin())
            ->test(OrderSummary::class, ['order' => $partly])
            ->assertViewHas('taxAmount', 76475)
            ->assertViewHas('itemRevenue', 520540)
            ->assertViewHas('grossProfit', 460540);
    }

    /**
     * Refunds take nothing off the freight until the goods are all back:
     * Rp111.000 goods with PPN inside, Rp15.000 freight, Rp120.000 back
     * leaves Rp6.000 of the freight.
     */
    public function test_a_refund_beyond_the_goods_comes_out_of_the_freight(): void
    {
        $order = $this->paidOrder(111000, true, checkoutTaxInclusive: true);
        $this->refund($order, 120000);

        $row = resolve(FinanceReportService::class)->profitAndMargin(now()->subDay(), now())['rows'][0];

        $this->assertSame([6000, 0, 0, 6000], [$row['shipping'], $row['ppn'], $row['item_revenue'], $row['net_revenue']]);
    }

    /**
     * An order holding PPN without tax lines does not say whether the PPN
     * was inside the prices: the report takes the stored PPN as inside them
     * and says which orders it could not split.
     */
    public function test_an_order_whose_tax_lines_do_not_prove_the_ppn_mode_is_disclosed(): void
    {
        $order = $this->paidOrder(100000, false, taxLine: false);

        $report = resolve(FinanceReportService::class)->profitAndMargin(now()->subDay(), now());

        $this->assertSame(1, $report['summary']['unproven_orders']);
        $this->assertFalse($report['rows'][0]['ppn_proven']);
        $this->assertSame([26000, 89000, 29000], [$report['rows'][0]['shipping'], $report['rows'][0]['item_revenue'], $report['rows'][0]['gross_profit']]);
        $admin = $this->admin();
        $this->actingAs($admin)
            ->get(route('shopper.reports.finance'))
            ->assertOk()
            ->assertSee('1 pesanan memakai ongkir & PPN perkiraan');
        $csv = $this->actingAs($admin)
            ->get(route('cpanel.reports.finance.export', ['tab' => 'margin', 'format' => 'csv', 'from' => now()->subDay()->toDateString(), 'to' => now()->toDateString()]))
            ->streamedContent();
        $this->assertStringContainsString('Perkiraan: PPN tercatat dianggap di dalam harga', $csv);
        Livewire::actingAs($admin)
            ->test(OrderSummary::class, ['order' => $order])
            ->assertViewHas('ppnProven', false)
            ->assertSee('Ongkir & PPN perkiraan');
    }

    /**
     * Without tax lines the parcel's recorded freight still proves PPN added
     * on top: the total minus goods minus that freight leaves the stored PPN.
     */
    public function test_the_parcel_freight_proves_ppn_added_on_top(): void
    {
        $this->paidOrder(100000, true, taxLine: false);

        $report = resolve(FinanceReportService::class)->profitAndMargin(now()->subDay(), now());

        $this->assertSame(0, $report['summary']['unproven_orders']);
        $this->assertSame([15000, 100000, 40000], [$report['rows'][0]['shipping'], $report['rows'][0]['item_revenue'], $report['rows'][0]['gross_profit']]);
    }

    /** @return array<string, array{int, int}> */
    public static function ppnInsideThePrices(): array
    {
        return [
            'the country PPN stored' => [11000, 40000],
            'no PPN stored: province PPN, country rate 0' => [0, 51000],
        ];
    }

    /**
     * An order from before checkout kept its tax: Rp111.000 goods with the
     * province's PPN inside, Rp15.000 freight on its parcel. The freight
     * proves the shipping, not the PPN inside the goods, which the order
     * stored by the country's zone. Every screen says the split is an
     * estimate and none calls its profit the lowest.
     */
    #[DataProvider('ppnInsideThePrices')]
    public function test_the_parcel_freight_does_not_prove_the_ppn_inside_the_prices(int $storedPpn, int $estimatedProfit): void
    {
        $order = $this->paidOrder(111000, true, taxLine: false);
        $order->update(['tax_amount' => $storedPpn]);
        $finance = resolve(FinanceReportService::class);

        $report = $finance->profitAndMargin(now()->subDay(), now());

        $this->assertSame([1, false], [$report['summary']['unproven_orders'], $report['rows'][0]['ppn_proven']]);
        $this->assertSame([15000, $storedPpn, $estimatedProfit], [$report['rows'][0]['shipping'], $report['rows'][0]['ppn'], $report['rows'][0]['gross_profit']]);
        $this->assertSame(1, $finance->promoRoi(now()->subDay(), now())['summary']['unproven_orders']);
        $admin = $this->admin();
        $this->actingAs($admin)
            ->get(route('shopper.reports.finance'))
            ->assertSee('1 pesanan memakai ongkir & PPN perkiraan')
            ->assertDontSee('terendah');
        Livewire::actingAs($admin)
            ->test(FinanceReports::class)
            ->call('setTab', 'promo')
            ->assertSee('1 pesanan memakai margin perkiraan')
            ->assertDontSee('terendah');
        $csv = $this->actingAs($admin)
            ->get(route('cpanel.reports.finance.export', ['tab' => 'margin', 'format' => 'csv', 'from' => now()->subDay()->toDateString(), 'to' => now()->toDateString()]))
            ->streamedContent();
        $this->assertStringContainsString('Perkiraan: PPN tercatat dianggap di dalam harga', $csv);
        Livewire::actingAs($admin)
            ->test(OrderSummary::class, ['order' => $order->fresh()])
            ->assertViewHas('ppnProven', false)
            ->assertSee('Ongkir & PPN perkiraan')
            ->assertDontSee('terendah');
    }

    /**
     * Checkout taxes by the province (11 % added on top in DKI here) while
     * Shopper rewrites the order's tax lines by the country (11 % inside the
     * prices). The order keeps what checkout charged: Rp111.000 goods +
     * Rp12.210 PPN + Rp15.000 freight = Rp138.210.
     */
    public function test_a_province_checkout_keeps_the_ppn_and_freight_the_buyer_paid(): void
    {
        $country = Country::query()->where('cca2', 'ID')->first() ?? Country::factory()->create(['cca2' => 'ID', 'name' => 'Indonesia']);
        foreach ([[null, true], ['JK', false]] as [$province, $inclusive]) {
            $zone = TaxZone::query()->updateOrCreate(['country_id' => $country->id, 'province_code' => $province], ['is_tax_inclusive' => $inclusive]);
            $zone->rates()->updateOrCreate(['is_default' => true], ['rate' => 11, 'code' => 'PPN11', 'name' => 'PPN']);
        }
        $currency = Currency::query()->where('code', 'IDR')->first() ?? Currency::factory()->create(['code' => 'IDR']);
        $zone = Zone::factory()->create(['is_enabled' => true, 'currency_id' => $currency->id]);
        $zone->countries()->attach($country->id);
        $carrier = Carrier::query()->create(['name' => 'Kurir Toko', 'slug' => 'manual', 'driver' => 'manual', 'is_enabled' => true]);
        $zone->carriers()->attach($carrier->id);
        $option = CarrierOption::query()->create(['carrier_id' => $carrier->id, 'zone_id' => $zone->id, 'name' => 'Reguler', 'price' => 15000, 'is_enabled' => true]);
        $warehouse = Inventory::factory()->create(['is_default' => true, 'country_id' => $country->id]);
        $product = Product::factory()->standard()->create(['published_at' => now()->subDay()]);
        $product->mutateStock($warehouse->id, 5);
        Price::query()->create(['priceable_type' => $product->getMorphClass(), 'priceable_id' => $product->id, 'amount' => 111000, 'cost_amount' => 60000, 'currency_id' => $currency->id]);
        $customer = User::factory()->create();
        $cart = Cart::query()->create(['currency_code' => 'IDR', 'customer_id' => $customer->id]);
        $cart->lines()->create(['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'quantity' => 1, 'unit_price_amount' => 111000]);
        $method = PaymentMethod::factory()->create(['driver' => 'manual', 'is_enabled' => true]);

        $this->actingAs($customer);
        $order = resolve(CreateOrder::class)->handle($this->storeCheckout($cart, [
            'shipping_address' => ['first_name' => 'Rina', 'last_name' => 'Pratiwi', 'street_address' => 'Jl. Sudirman 10', 'city' => 'Jakarta', 'state' => 'JK', 'postal_code' => '10110', 'phone_number' => '081234567890', 'country_id' => $country->id],
            'shipping_option' => [['id' => $option->id, 'name' => 'Reguler', 'price' => 15000, 'amount' => 15000, 'driver' => 'manual', 'carrier_id' => $carrier->id]],
            'allocation_plan' => new AllocationPlan([new ShipmentDraft($warehouse->id, [['purchasable_type' => $product->getMorphClass(), 'purchasable_id' => $product->id, 'qty' => 1]])]),
            'payment' => [['id' => $method->id, 'driver' => 'manual', 'title' => 'Transfer']],
        ]), $cart);
        $order->update(['paid_at' => now(), 'payment_status' => PaymentStatus::Paid, 'status' => OrderStatus::Processing]);

        $this->assertSame([138210, 12210], [(int) $order->price_amount, (int) $order->fresh()->tax_amount]);
        $row = resolve(FinanceReportService::class)->profitAndMargin(now()->subDay(), now())['rows'][0];
        $this->assertSame([15000, 12210, 111000, 51000, true], [$row['shipping'], $row['ppn'], $row['item_revenue'], $row['gross_profit'], $row['ppn_proven']]);
        Livewire::actingAs($this->admin())
            ->test(OrderSummary::class, ['order' => $order->fresh()])
            ->assertViewHas('shippingPrice', 15000)
            ->assertViewHas('taxAmount', 12210)
            ->assertViewHas('isTaxInclusive', false)
            ->assertViewHas('grossProfit', 51000);
    }

    /**
     * An order from before checkout kept its tax: its tax lines say PPN
     * inside the prices (the country's zone), its parcel says Rp15.000
     * freight, and Rp138.210 cannot be both. Nothing is proven: the report
     * takes the stored PPN as inside the prices and says so, and the order page shows the
     * parcel's cost and the freight the total holds as two lines.
     */
    public function test_tax_lines_the_parcel_freight_contradicts_prove_nothing(): void
    {
        $order = $this->paidOrder(111000, true);
        $order->update(['price_amount' => 138210]);

        $report = resolve(FinanceReportService::class)->profitAndMargin(now()->subDay(), now());

        $this->assertSame(1, $report['summary']['unproven_orders']);
        $row = $report['rows'][0];
        $this->assertSame([27210, 11000, 100000, 40000, false], [$row['shipping'], $row['ppn'], $row['item_revenue'], $row['gross_profit'], $row['ppn_proven']]);
        Livewire::actingAs($this->admin())
            ->test(OrderSummary::class, ['order' => $order->fresh()])
            ->assertViewHas('shippingPrice', 15000)
            ->assertViewHas('chargedShipping', 27210)
            ->assertSeeInOrder(['Biaya kirim paket', '15.000', 'Ongkir dalam total (perkiraan)', '27.210']);
    }

    /**
     * Zero stored PPN is the country's zone too: checkout may have added the
     * province's Rp12.210. The parcel's Rp15.000 does not leave Rp138.210
     * minus the goods, so nothing is proven.
     */
    public function test_zero_stored_ppn_the_parcel_freight_contradicts_proves_nothing(): void
    {
        $order = $this->paidOrder(111000, true, taxLine: false);
        $order->update(['price_amount' => 138210, 'tax_amount' => 0]);

        $row = resolve(FinanceReportService::class)->profitAndMargin(now()->subDay(), now())['rows'][0];

        $this->assertSame([27210, 0, false], [$row['shipping'], $row['ppn'], $row['ppn_proven']]);
        Livewire::actingAs($this->admin())
            ->test(OrderSummary::class, ['order' => $order->fresh()])
            ->assertSeeInOrder(['Biaya kirim paket', '15.000', 'Ongkir dalam total (perkiraan)', '27.210']);
    }

    /**
     * Without a recorded freight, the country's tax line cannot tell Rp27.210
     * freight with Rp11.000 PPN inside the prices from a province checkout's
     * Rp15.000 freight and Rp12.210 PPN added on top. Every place that shows
     * the split says it is an estimate.
     */
    public function test_tax_lines_without_a_recorded_freight_prove_nothing(): void
    {
        $order = $this->paidOrder(111000, false);
        $order->update(['price_amount' => 138210]);
        $reports = resolve(FinanceReportService::class);

        $row = $reports->profitAndMargin(now()->subDay(), now())['rows'][0];

        $this->assertSame([27210, 11000, 100000, false], [$row['shipping'], $row['ppn'], $row['item_revenue'], $row['ppn_proven']]);
        $this->assertSame(1, $reports->promoRoi(now()->subDay(), now())['summary']['unproven_orders']);
        $admin = $this->admin();
        $this->actingAs($admin)
            ->get(route('shopper.reports.finance'))
            ->assertOk()
            ->assertSeeInOrder([$order->number, 'Rp 27.210 *', 'Rp 11.000 *']);
        $csv = $this->actingAs($admin)
            ->get(route('cpanel.reports.finance.export', ['tab' => 'margin', 'format' => 'csv', 'from' => now()->subDay()->toDateString(), 'to' => now()->toDateString()]))
            ->streamedContent();
        $this->assertStringContainsString('Perkiraan: PPN tercatat dianggap di dalam harga', $csv);
        Livewire::actingAs($admin)
            ->test(OrderSummary::class, ['order' => $order->fresh()])
            ->assertSeeInOrder(['Pengiriman (perkiraan)', '27.210', 'Pajak (perkiraan)', '11.000']);
    }

    /**
     * Promo ROI uses the same goods revenue as the margin tab, estimate
     * included: it says how many of a coupon's orders it estimated.
     */
    public function test_promo_roi_counts_the_orders_whose_margin_is_estimated(): void
    {
        $this->paidOrder(100000, false, taxLine: false);
        $this->paidOrder(100000, true);

        $promo = resolve(FinanceReportService::class)->promoRoi(now()->subDay(), now());

        $this->assertSame(1, $promo['summary']['unproven_orders']);
        $this->assertEqualsCanonicalizing([0, 1], array_column($promo['rows'], 'unproven_orders'));
        $admin = $this->admin();
        Livewire::actingAs($admin)
            ->test(FinanceReports::class)
            ->call('setTab', 'promo')
            ->assertSee('1 pesanan memakai margin perkiraan');
        $csv = $this->actingAs($admin)
            ->get(route('cpanel.reports.finance.export', ['tab' => 'promo', 'format' => 'csv', 'from' => now()->subDay()->toDateString(), 'to' => now()->toDateString()]))
            ->streamedContent();
        $this->assertStringContainsString('Pesanan Margin Perkiraan', $csv);
    }

    /** @return array<string, array{PaymentStatus, int, int, int}> */
    public static function cancelledOrders(): array
    {
        return [
            'COD or unpaid transfer' => [PaymentStatus::Voided, 0, 0, 0],
            'cancelled by an older release' => [PaymentStatus::Pending, 0, 0, 0],
            'paid, refund still due' => [PaymentStatus::Paid, 126000, 100000, 100000],
        ];
    }

    #[DataProvider('cancelledOrders')]
    public function test_a_cancelled_order_nobody_paid_shows_no_settlement_or_profit(PaymentStatus $payment, int $settlement, int $revenue, int $profit): void
    {
        $order = $this->paidOrder(100000, true);
        $order->update(['status' => OrderStatus::Cancelled, 'payment_status' => $payment]);

        Livewire::actingAs($this->admin())
            ->test(OrderSummary::class, ['order' => $order->fresh()])
            ->assertViewHas('total', 126000)
            ->assertViewHas('netSettlement', $settlement)
            ->assertViewHas('itemRevenue', $revenue)
            ->assertViewHas('grossProfit', $profit);
    }

    private function paidOrder(int $unitPrice, bool $parcelRow, int $freight = 15000, bool $taxLine = true, ?bool $checkoutTaxInclusive = null): Order
    {
        $order = Order::factory()->create([
            'metadata' => $checkoutTaxInclusive === null ? null : json_encode([OrderTotalSplit::CHECKOUT_TOTALS => ['shipping' => $freight, 'tax_inclusive' => $checkoutTaxInclusive]]),
            'number' => 'ORD-MRG-'.uniqid(),
            'customer_id' => User::factory()->create()->id,
            'currency_code' => 'IDR',
            'price_amount' => $freight + 111000,
            'tax_amount' => 11000,
            'discount_id' => Discount::factory()->create()->id,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'paid_at' => now(),
        ]);
        $item = OrderItem::query()->create([
            'order_id' => $order->id,
            'name' => 'Kemeja',
            'sku' => 'KMJ-01',
            'product_type' => 'product',
            'product_id' => 1,
            'quantity' => 1,
            'unit_price_amount' => $unitPrice,
            'unit_cost_amount' => 60000,
        ]);

        // PPN 11% as checkout stores it: Rp11.000 added to Rp100.000, or inside Rp111.000.
        if ($taxLine) {
            OrderTaxLine::query()->create([
                'taxable_type' => $item->getMorphClass(),
                'taxable_id' => $item->id,
                'code' => 'PPN',
                'name' => 'PPN',
                'rate' => 11,
                'amount' => 11000,
            ]);
        }

        if ($parcelRow) {
            OrderShipment::query()->create([
                'order_id' => $order->id,
                'inventory_id' => Inventory::factory()->create()->id,
                'carrier_name' => 'JNE',
                'cost' => $freight,
                'status' => 'pending',
            ]);
        }

        return $order;
    }

    /** Staging order 62: Rp771.700 goods with Rp76.475 PPN inside, Rp21.800 freight. */
    private function refundedOrder(int $refund): Order
    {
        $order = $this->paidOrder(771700, true, freight: 21800, checkoutTaxInclusive: true);
        $order->update(['price_amount' => 793500, 'tax_amount' => 76475]);
        $this->refund($order, $refund);

        return $order->fresh();
    }

    private function refund(Order $order, int $amount): void
    {
        OrderRefund::query()->create([
            'order_id' => $order->id,
            'amount' => $amount,
            'currency' => 'IDR',
            'status' => OrderRefundStatus::Refunded,
            'reason' => 'Retur',
        ]);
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
