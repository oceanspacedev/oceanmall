<?php

declare(strict_types=1);

namespace Tests\Feature\Bundles;

use App\Actions\Product\SaveBundle;
use App\Models\OrderShipment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Stock\BundleContents;
use App\Support\OrderDocumentPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ProductType;
use Shopper\Core\Models\Inventory;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A bundle is assembled at packing: the pick list counts the shelf SKUs it
 * consists of and says what to assemble for which order, the packing slip
 * and the order page list a bundle line's contents. All of it as the order
 * was sold (what its items say they were made of), never as the bundle is
 * linked now.
 */
final class BundleWarehouseDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private ProductVariant $bundle;

    private ProductVariant $case;

    private ProductVariant $glass;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureShopperCpanel();
        Role::query()->firstOrCreate(['name' => config('shopper.admin.roles.admin'), 'guard_name' => 'web']);
        $this->admin = User::factory()->create();
        $this->admin->assignRole(config('shopper.admin.roles.admin'));

        $listing = Product::factory()->create(['name' => 'Set iPhone 17', 'type' => ProductType::Variant]);
        $this->bundle = ProductVariant::query()->create(['product_id' => $listing->id, 'name' => 'Bundle Case + TG', 'sku' => 'SET-10']);
        $this->case = ProductVariant::query()->create(['product_id' => $listing->id, 'name' => 'Case Clear', 'sku' => 'SET-19']);
        $this->glass = ProductVariant::query()->create(['product_id' => $listing->id, 'name' => 'TG Clear', 'sku' => 'SET-01']);
    }

    public function test_a_bundle_and_the_same_component_sold_alone_add_up_on_the_pick_list(): void
    {
        $jakarta = Inventory::factory()->create(['name' => 'Gudang Jakarta', 'code' => 'JKT']);
        $bundleOrder = $this->order('ORD-BUNDLE');
        $this->parcel($bundleOrder, $jakarta, [[$this->bundleLine($bundleOrder, 2), 2]]);
        $single = $this->order('ORD-SINGLE');
        $this->parcel($single, $jakarta, [[$this->line($single, $this->case, 1), 1]]);

        $this->assertSame([
            ['inventory_id' => $jakarta->id, 'name' => 'Gudang Jakarta (JKT)', 'items' => [
                ['name' => 'Set iPhone 17 / Case Clear', 'sku' => 'SET-19', 'qty' => 5, 'orders' => ['ORD-BUNDLE', 'ORD-SINGLE']],
                ['name' => 'Set iPhone 17 / TG Clear', 'sku' => 'SET-01', 'qty' => 2, 'orders' => ['ORD-BUNDLE']],
            ], 'bundles' => [
                ['name' => 'Set iPhone 17 / Bundle Case + TG', 'sku' => 'SET-10', 'qty' => 2, 'contents' => ['2 × Case Clear (SET-19), total 4', '1 × TG Clear (SET-01), total 2'], 'orders' => ['ORD-BUNDLE']],
            ]],
        ], $this->pickList([$bundleOrder, $single])->viewData('warehouses'));

        $this->pickList([$bundleOrder, $single])
            ->assertSeeInOrder(['SET-19', 'Set iPhone 17 / Case Clear', '5', 'ORD-BUNDLE, ORD-SINGLE'])
            ->assertSeeInOrder(['Rakit paket', 'SET-10', 'Set iPhone 17 / Bundle Case + TG', '2 × Case Clear (SET-19), total 4', '1 × TG Clear (SET-01), total 2', '2', 'ORD-BUNDLE']);

        $pdf = $this->pickList([$bundleOrder, $single], download: true)->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringContainsString('(Set iPhone 17 / Case Clear)', $pdf);
        $this->assertStringContainsString('(Rakit paket)', $pdf);
        $this->assertStringContainsString("(2 \xD7 Case Clear \\(SET-19\\), total 4)", $pdf);
    }

    public function test_two_warehouses_pick_and_assemble_apart(): void
    {
        $jakarta = Inventory::factory()->create(['name' => 'Gudang Jakarta', 'code' => 'JKT']);
        $surabaya = Inventory::factory()->create(['name' => 'Gudang Surabaya', 'code' => 'SBY']);
        $first = $this->order('ORD-JKT');
        $this->parcel($first, $jakarta, [[$this->bundleLine($first, 1), 1]]);
        $second = $this->order('ORD-SBY');
        $this->parcel($second, $surabaya, [[$this->bundleLine($second, 3), 3]]);

        $warehouses = $this->pickList([$first, $second])->viewData('warehouses');

        $this->assertSame(
            [
                [$jakarta->id, [['SET-19', 2], ['SET-01', 1]], [['SET-10', 1, ['ORD-JKT']]]],
                [$surabaya->id, [['SET-19', 6], ['SET-01', 3]], [['SET-10', 3, ['ORD-SBY']]]],
            ],
            array_map(static fn (array $w): array => [
                $w['inventory_id'],
                array_map(static fn (array $item): array => [$item['sku'], $item['qty']], $w['items']),
                array_map(static fn (array $bundle): array => [$bundle['sku'], $bundle['qty'], $bundle['orders']], $w['bundles']),
            ], $warehouses),
        );
    }

    public function test_an_order_placed_before_its_sku_became_a_bundle_picks_the_sku_itself(): void
    {
        $jakarta = Inventory::factory()->create(['name' => 'Gudang Jakarta', 'code' => 'JKT']);
        $order = $this->order('ORD-BEFORE');
        $this->parcel($order, $jakarta, [[$this->line($order, $this->bundle, 2), 2]]);
        resolve(SaveBundle::class)->handle($this->bundle, [
            ['type' => 'variant', 'id' => $this->case->id, 'quantity' => 2],
            ['type' => 'variant', 'id' => $this->glass->id, 'quantity' => 1],
        ]);

        $this->assertSame([
            ['inventory_id' => $jakarta->id, 'name' => 'Gudang Jakarta (JKT)', 'items' => [
                ['name' => 'Set iPhone 17 / Bundle Case + TG', 'sku' => 'SET-10', 'qty' => 2, 'orders' => ['ORD-BEFORE']],
            ], 'bundles' => []],
        ], $this->pickList([$order])->viewData('warehouses'));

        $this->actingAs($this->admin)
            ->get(route('shopper.orders.warehouse.packing-slip', $order))
            ->assertOk()
            ->assertDontSee('Isi per paket');
    }

    public function test_a_sku_that_shares_another_skus_stock_is_picked_under_that_sku_without_assembly(): void
    {
        $jakarta = Inventory::factory()->create(['name' => 'Gudang Jakarta', 'code' => 'JKT']);
        $alias = ProductVariant::query()->create(['product_id' => $this->case->product_id, 'name' => 'Case Clear (promo)', 'sku' => 'SET-19P']);
        $order = $this->order('ORD-ALIAS');
        $item = $this->line($order, $alias, 2, [[$this->case, 1]]);
        $this->parcel($order, $jakarta, [[$item, 2]]);

        $this->assertSame([
            ['inventory_id' => $jakarta->id, 'name' => 'Gudang Jakarta (JKT)', 'items' => [
                ['name' => 'Set iPhone 17 / Case Clear', 'sku' => 'SET-19', 'qty' => 2, 'orders' => ['ORD-ALIAS']],
            ], 'bundles' => []],
        ], $this->pickList([$order])->viewData('warehouses'));
    }

    public function test_the_pick_list_reads_the_contents_of_any_number_of_orders_in_the_same_queries(): void
    {
        $jakarta = Inventory::factory()->create(['name' => 'Gudang Jakarta', 'code' => 'JKT']);
        $orders = collect(range(1, 4))->map(function (int $n) use ($jakarta): Order {
            $order = $this->order('ORD-Q'.$n);
            $this->parcel($order, $jakarta, [[$this->bundleLine($order, 1), 1]]);

            return $order;
        });
        $plain = collect(range(1, 4))->map(function (int $n) use ($jakarta): Order {
            $order = $this->order('ORD-P'.$n);
            $this->parcel($order, $jakarta, [[$this->line($order, $this->case, 1), 1]]);

            return $order;
        });

        $count = function (iterable $orders): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->pickList($orders);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->pickList($plain); // Roles and permissions are read once.

        // Whatever the list asks per order anyway, bundles add the same few queries for one order or four.
        $this->assertSame(
            $count($orders->take(1)) - $count($plain->take(1)),
            $count($orders) - $count($plain),
        );
    }

    public function test_the_packing_slip_lists_a_bundle_lines_contents_per_bundle_and_in_total(): void
    {
        $jakarta = Inventory::factory()->create(['name' => 'Gudang Jakarta', 'code' => 'JKT']);
        $order = $this->order('ORD-SLIP');
        $this->bundleLine($order, 2);
        $this->line($order, $this->glass, 1);

        $this->actingAs($this->admin)
            ->get(route('shopper.orders.warehouse.packing-slip', $order))
            ->assertOk()
            ->assertSeeInOrder(['Set iPhone 17 / Bundle Case + TG', 'Isi per paket:', '2 × Case Clear (SET-19), total 4', '1 × TG Clear (SET-01), total 2', 'SET-10', 'Set iPhone 17 / TG Clear', 'SET-01']);

        $pdf = $this->actingAs($this->admin)
            ->get(route('shopper.orders.warehouse.packing-slip', ['order' => $order, 'download' => 1]))
            ->assertOk()
            ->getContent();
        $this->assertSame(1, substr_count($pdf, '(Isi per paket:)'));
        $this->assertStringContainsString("(2 \xD7 Case Clear \\(SET-19\\), total 4)", $pdf);
        $this->assertStringContainsString("(1 \xD7 TG Clear \\(SET-01\\), total 2)", $pdf);
    }

    /**
     * The picker assembles what the pick list says, the packer checks it
     * against the slip: both read per bundle, with the total beside it, so
     * neither paper can be taken for the other's number.
     */
    public function test_the_pick_list_and_the_packing_slip_give_the_same_numbers_per_bundle_and_in_total(): void
    {
        $jakarta = Inventory::factory()->create(['name' => 'Gudang Jakarta', 'code' => 'JKT']);
        $order = $this->order('ORD-SAME');
        $item = $this->bundleLine($order, 2);
        $this->parcel($order, $jakarta, [[$item, 2]]);
        $lines = ['2 × Case Clear (SET-19), total 4', '1 × TG Clear (SET-01), total 2'];

        $pickList = $this->pickList([$order]);
        $slip = $this->packingSlip($order);

        $this->assertSame($lines, $pickList->viewData('warehouses')[0]['bundles'][0]['contents']);
        $this->assertSame($lines, $slip->viewData('contents')[$item->id]);
        $pickList->assertSeeInOrder(['Rakit paket', 'per paket', 'Rakit', 'SET-10', 'Set iPhone 17 / Bundle Case + TG', ...$lines, '2', 'ORD-SAME']);
        $slip->assertSeeInOrder(['Set iPhone 17 / Bundle Case + TG', 'Isi per paket:', ...$lines, 'SET-10', '2']);

        foreach ([$this->pickList([$order], download: true), $this->packingSlip($order, download: true)] as $download) {
            $pdf = (string) $download->getContent();
            $this->assertMatchesRegularExpression('/\((Paket dan isi|Isi) per paket:?\)/', $pdf);

            foreach ($lines as $line) {
                $this->assertStringContainsString('('.str_replace(['(', ')', '×'], ['\\(', '\\)', "\xD7"], $line).')', $pdf);
            }
        }
    }

    /**
     * Ten components with names near the column's 255 characters, two
     * bundles: the contents run past a page. They used to be drawn as one
     * row, below the page's edge, so the last components never reached the
     * paper.
     */
    public function test_contents_taller_than_a_page_run_onto_the_next_page(): void
    {
        $jakarta = Inventory::factory()->create(['name' => 'Gudang Jakarta', 'code' => 'JKT']);
        $parts = [];
        $lines = [];
        foreach (range(1, 10) as $n) {
            $name = sprintf('PELINDUNG LAYAR TEMPERED GLASS ANTI GORES PREMIUM DENGAN LAPISAN OLEOFOBIK, BINGKAI APLIKATOR DAN KAIN PEMBERSIH UNTUK PONSEL LIPAT SERI TERBARU UKURAN BESAR, KEMASAN ISI ULANG BERGARANSI RESMI DARI DISTRIBUTOR NASIONAL, CADANGAN TAMBAHAN TOKO BAGIAN %02d', $n);
            $part = ProductVariant::query()->create(['product_id' => $this->case->product_id, 'name' => $name, 'sku' => sprintf('BND-PART-%02d', $n)]);
            $parts[] = [$part, 2];
            $lines[] = sprintf('2 × %s (BND-PART-%02d), total 4', $name, $n);
        }
        $order = $this->order('ORD-LONG');
        $this->parcel($order, $jakarta, [[$this->line($order, $this->bundle, 2, $parts), 2]]);

        foreach (['pick list' => $this->pickList([$order], download: true), 'packing slip' => $this->packingSlip($order, download: true)] as $paper => $download) {
            $pdf = (string) $download->getContent();
            preg_match_all('/MediaBox \[0 0 ([\d.]+) ([\d.]+)\]/', $pdf, $pages);
            $height = (float) $pages[2][0];
            preg_match_all('/1 0 0 1 (-?[\d.]+) (-?[\d.]+) Tm \(((?:\\\\.|[^\\\\)])*)\) Tj/', $pdf, $texts, PREG_SET_ORDER);
            preg_match_all('/(-?[\d.]+) (-?[\d.]+) (-?[\d.]+) (-?[\d.]+) re [SfB]/', $pdf, $boxes, PREG_SET_ORDER);

            $this->assertGreaterThan(1, count($pages[0]), $paper.' runs onto a second page.');
            foreach ($texts as [, , $y, $text]) {
                $this->assertGreaterThanOrEqual(0.0, (float) $y, $paper.': "'.$text.'" is drawn below the page.');
                $this->assertLessThanOrEqual($height, (float) $y, $paper.': "'.$text.'" is drawn above the page.');
            }
            foreach ($boxes as [, , $y]) {
                $this->assertGreaterThanOrEqual(0.0, (float) $y, $paper.': a row border reaches below the page.');
            }

            // Every component line, whole and in order, in the column the contents are printed in.
            $unescape = static fn (string $text): string => str_replace(['\\(', '\\)', '\\\\'], ['(', ')', '\\'], $text);
            $column = collect($texts)->first(static fn (array $text): bool => str_contains($unescape($text[3]), '(BND-PART-01)'))[1];
            $printed = collect($texts)->where(1, $column)->map(static fn (array $text): string => $unescape($text[3]))->implode(' ');
            $this->assertSame(iconv('UTF-8', 'Windows-1252', implode(' ', $lines)), $printed, $paper);
        }
    }

    /**
     * Contents that end the page's row right at the 40 pt bottom margin (ten
     * components), and contents cut across pages (thirty). The border is a
     * 0.5 pt stroke centred on the row's edge: the first slip drew it at
     * 40.06 pt, so its outer half reached 39.81 pt, into the margin. No
     * border's outer edge and no text crosses the margin.
     */
    public function test_no_row_border_reaches_into_the_bottom_margin(): void
    {
        $order = $this->order('ORD-EDGE');
        $item = $this->bundleLine($order, 1);
        $order->setRelation('shippingAddress', null)->setRelation('customer', null);

        foreach ([10, 30] as $count) {
            $parts = array_map(static fn (int $n): string => '1 × '.str_repeat('W', $n <= 8 ? 125 : 95).' (SKU-'.$n.')', range(1, $count));
            $pdf = OrderDocumentPdf::packingSlip($order, [], [$item->id => $parts]);

            preg_match_all('/([\d.]+) w [^\n]+\n([\d.]+) ([\d.]+) [\d.]+ [\d.]+ re [SB]/', $pdf, $borders, PREG_SET_ORDER);
            $this->assertNotEmpty($borders);
            foreach ($borders as [$op, $stroke, , $y]) {
                $this->assertGreaterThanOrEqual(40.0, round((float) $y - (float) $stroke / 2, 2), $count.' components: a border reaches into the bottom margin: '.$op);
            }
            preg_match_all('/1 0 0 1 -?[\d.]+ (-?[\d.]+) Tm \(((?:\\\\.|[^\\\\)])*)\) Tj/', $pdf, $texts, PREG_SET_ORDER);
            $this->assertNotEmpty($texts);
            foreach ($texts as [, $y, $text]) {
                $this->assertGreaterThanOrEqual(40.0, (float) $y, $count.' components: "'.$text.'" is drawn in the bottom margin.');
            }
        }
    }

    public function test_the_order_page_lists_a_bundle_lines_contents(): void
    {
        $order = $this->order('ORD-PAGE');
        $this->bundleLine($order, 3);
        $this->line($order, $this->glass, 1);

        $page = $this->actingAs($this->admin)
            ->get(route('shopper.orders.detail', $order))
            ->assertOk()
            ->assertSeeInOrder(['Set iPhone 17 / Bundle Case + TG', 'Isi per paket:', '2 × Case Clear (SET-19), total 6', '1 × TG Clear (SET-01), total 3', 'Set iPhone 17 / TG Clear']);

        $this->assertSame(1, substr_count((string) $page->getContent(), 'Isi per paket:'));
    }

    /** @param  iterable<Order>  $orders */
    private function pickList(iterable $orders, bool $download = false): TestResponse
    {
        return $this->actingAs($this->admin)
            ->get(route('shopper.orders.warehouse.pick-list', array_filter([
                'orders' => collect($orders)->pluck('id')->implode(','),
                'download' => $download ? 1 : null,
            ])))
            ->assertOk();
    }

    private function packingSlip(Order $order, bool $download = false): TestResponse
    {
        return $this->actingAs($this->admin)
            ->get(route('shopper.orders.warehouse.packing-slip', array_filter(['order' => $order, 'download' => $download ? 1 : null])))
            ->assertOk();
    }

    private function order(string $number): Order
    {
        return Order::factory()->create([
            'number' => $number,
            'currency_code' => 'IDR',
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'payment_method_id' => null,
        ]);
    }

    /**
     * @param  list<array{0: ProductVariant, 1: int}>|null  $contents  What one unit was made of when it was sold; null = as linked then
     */
    private function line(Order $order, ProductVariant $sku, int $quantity, ?array $contents = null): OrderItem
    {
        return OrderItem::query()->create([
            'order_id' => $order->id,
            'name' => 'Set iPhone 17 / '.$sku->name,
            'sku' => $sku->sku,
            'product_type' => 'variant',
            'product_id' => $sku->id,
            'quantity' => $quantity,
            'unit_price_amount' => 50000,
            ...($contents === null ? [] : [BundleContents::COLUMN => array_map(static fn (array $component): array => [
                'type' => 'variant', 'id' => $component[0]->id, 'name' => $component[0]->name, 'sku' => $component[0]->sku, 'quantity' => $component[1],
            ], $contents)]),
        ]);
    }

    /** A line of the bundle as it was sold: 2 cases and 1 glass a bundle. */
    private function bundleLine(Order $order, int $units): OrderItem
    {
        return $this->line($order, $this->bundle, $units, [[$this->case, 2], [$this->glass, 1]]);
    }

    /** @param  list<array{OrderItem, int}>  $lines */
    private function parcel(Order $order, Inventory $inventory, array $lines): OrderShipment
    {
        $shipment = OrderShipment::query()->create(['order_id' => $order->id, 'inventory_id' => $inventory->id, 'status' => 'pending']);

        foreach ($lines as [$item, $qty]) {
            $shipment->lines()->create(['purchasable_type' => $item->product_type, 'purchasable_id' => $item->product_id, 'qty' => $qty]);
        }

        return $shipment;
    }
}
