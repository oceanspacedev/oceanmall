<?php

declare(strict_types=1);

namespace Tests\Feature\Cpanel;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopper\Core\Enum\OrderStatus;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Enum\ShippingStatus;
use Shopper\Core\Models\Discount;
use Shopper\Core\Models\Order;
use Shopper\Core\Models\OrderItem;
use Shopper\Core\Models\PaymentMethod;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * `/cpanel/reports/finance/export` must download a real CSV / XLSX file for every
 * tab of the finance report page, filtered to the requested date range.
 */
final class FinanceExportTest extends TestCase
{
    use RefreshDatabase;

    private const FROM = '2026-11-12';

    private const TO = '2026-12-11';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-11 10:00:00');

        $this->configureShopperCpanel();
        $this->admin = User::factory()->create(['email' => 'finance-export@example.com']);
        $this->admin->assignRole(config('shopper.admin.roles.admin'));

        $method = PaymentMethod::factory()->create([
            'title' => 'BCA Virtual Account',
            'slug' => 'bca-va',
            'driver' => 'komerce',
            'is_enabled' => true,
        ]);
        $discount = Discount::factory()->create(['code' => 'HEMAT10']);

        $this->paidOrder('IN-RANGE-1', 'INV-IN-1', '2026-11-12 01:00:00', 100000, $method->id, $discount->id);
        // Last day of the range (late evening) must be included.
        $this->paidOrder('IN-RANGE-2', 'INV-IN-2', '2026-12-11 16:00:00', 50000, $method->id, null);
        $this->paidOrder('OUT-RANGE', 'INV-OUT', '2026-10-01 10:00:00', 999000, $method->id, $discount->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, array{string, list<string>, list<string>}>
     */
    public static function tabs(): array
    {
        return [
            'margin' => ['margin', ['Invoice', 'No Order', 'Tanggal Bayar', 'Pelanggan', 'Bruto', 'Diskon', 'Ongkir', 'PPN', 'COGS', 'Refund', 'Biaya Gateway', 'Net Revenue', 'Pendapatan Barang', 'Gross Profit', 'Margin %', 'Rincian PPN'], ['INV-IN-1', 'INV-IN-2']],
            'ppn' => ['ppn', ['Invoice', 'No Order', 'Tanggal Bayar', 'Pelanggan', 'DPP', 'PPN 11%', 'Total'], ['INV-IN-1', 'INV-IN-2']],
            'promo' => ['promo', ['Kode Promo', 'Pesanan Dibayar', 'Total Diskon', 'GMV Teratribusi', 'Margin Bersih', 'Pesanan Margin Perkiraan'], ['HEMAT10']],
            'settlement' => ['settlement', ['Driver', 'Metode Pembayaran', 'Pesanan', 'Bruto', 'Biaya Gateway', 'Net Settlement'], ['komerce']],
        ];
    }

    /**
     * @param  list<string>  $headers
     * @param  list<string>  $expectedFirstColumn
     */
    #[DataProvider('tabs')]
    public function test_csv_export_downloads_rows_within_date_range(string $tab, array $headers, array $expectedFirstColumn): void
    {
        $response = $this->actingAs($this->admin)->get($this->exportUrl($tab, 'csv'));

        $response->assertOk();
        $this->assertInstanceOf(StreamedResponse::class, $response->baseResponse);
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString(
            "attachment; filename=oceanmall-{$tab}-20261112-to-20261211.csv",
            (string) $response->headers->get('Content-Disposition'),
        );

        $body = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body, 'CSV must carry a UTF-8 BOM for Excel.');

        $rows = array_map(
            static fn (string $line): array => str_getcsv($line, ',', '"', ''),
            array_values(array_filter(explode("\n", substr($body, 3)), static fn (string $l): bool => $l !== '')),
        );

        $this->assertSame($headers, $rows[0]);
        $this->assertDataRows($tab, array_slice($rows, 1), $expectedFirstColumn);
    }

    /**
     * @param  list<string>  $headers
     * @param  list<string>  $expectedFirstColumn
     */
    #[DataProvider('tabs')]
    public function test_xlsx_export_downloads_valid_workbook_within_date_range(string $tab, array $headers, array $expectedFirstColumn): void
    {
        $response = $this->actingAs($this->admin)->get($this->exportUrl($tab, 'xlsx'));

        $response->assertOk();
        $file = $response->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $file);
        $this->assertStringContainsString('spreadsheetml.sheet', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString(
            "attachment; filename=oceanmall-{$tab}-20261112-to-20261211.xlsx",
            (string) $response->headers->get('Content-Disposition'),
        );

        $path = $file->getFile()->getPathname();
        $this->assertSame("PK\x03\x04", (string) file_get_contents($path, false, null, 0, 4), 'XLSX must be a zip container.');

        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = array_map(static fn (mixed $v): string => (string) $v, $row->toArray());
            }
            break;
        }
        $reader->close();
        @unlink($path);

        $this->assertSame($headers, $rows[0]);
        $this->assertDataRows($tab, array_slice($rows, 1), $expectedFirstColumn);
    }

    public function test_the_exact_links_from_the_report_page_download_files(): void
    {
        $this->actingAs($this->admin)
            ->get(route('shopper.reports.finance'))
            ->assertOk()
            ->assertSee(e($this->exportUrl('margin', 'csv')), false)
            ->assertSee(e($this->exportUrl('margin', 'xlsx')), false);

        foreach (['csv', 'xlsx'] as $format) {
            $this->actingAs($this->admin)
                ->get("/cpanel/reports/finance/export?tab=margin&format={$format}&from=2026-11-12&to=2026-12-11")
                ->assertOk()
                ->assertDownload("oceanmall-margin-20261112-to-20261211.{$format}");
        }
    }

    public function test_unknown_tab_and_malformed_dates_fall_back_instead_of_erroring(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('cpanel.reports.finance.export', ['tab' => '../evil', 'format' => 'csv', 'from' => 'not-a-date', 'to' => 'xx']));

        $response->assertOk();
        $this->assertStringContainsString(
            'filename=oceanmall-margin-20261112-to-20261211.csv',
            (string) $response->headers->get('Content-Disposition'),
        );
        $this->assertStringContainsString('INV-IN-1', $response->streamedContent());
    }

    public function test_xlsx_export_leaves_no_orphan_temp_files(): void
    {
        $before = glob(sys_get_temp_dir().'/om-finance-*') ?: [];

        $response = $this->actingAs($this->admin)->get($this->exportUrl('ppn', 'xlsx'));
        $response->assertOk();
        $response->baseResponse->sendContent(); // triggers deleteFileAfterSend()

        $after = glob(sys_get_temp_dir().'/om-finance-*') ?: [];
        $this->assertSame([], array_values(array_diff($after, $before)));
    }

    public function test_csv_and_xlsx_exports_neutralize_spreadsheet_formula_injection_on_text_cells(): void
    {
        $method = PaymentMethod::query()->firstOrFail();

        $cases = [
            ['=CMD|\' /C calc\'!A0', "'=CMD|' /C calc'!A0 Test"],
            ['+1+1', "'+1+1 Test"],
            ['-2+3', "'-2+3 Test"],
            ['@SUM(A1:A2)', "'@SUM(A1:A2) Test"],
        ];

        foreach ($cases as $idx => [$firstName, $expectedCell]) {
            $customer = User::factory()->create([
                'first_name' => $firstName,
                'last_name' => 'Test',
                'email' => "formula-{$idx}@example.com",
            ]);

            Order::factory()->create([
                'customer_id' => $customer->id,
                'number' => "FORMULA-{$idx}",
                'invoice_number' => null, // renders standalone "-" placeholder, must stay "-"
                'price_amount' => 40000,
                'payment_method_id' => $method->id,
                'status' => OrderStatus::Processing,
                'payment_status' => PaymentStatus::Paid,
                'shipping_status' => ShippingStatus::Unfulfilled,
                'paid_at' => '2026-12-10 10:00:00',
                'created_at' => '2026-12-10 10:00:00',
            ]);
        }

        // CSV verification
        $csvResponse = $this->actingAs($this->admin)->get($this->exportUrl('margin', 'csv'));
        $csvResponse->assertOk();
        $csvBody = $csvResponse->streamedContent();
        $csvRows = array_map(
            static fn (string $line): array => str_getcsv($line, ',', '"', ''),
            array_values(array_filter(explode("\n", substr($csvBody, 3)), static fn (string $l): bool => $l !== '')),
        );
        $csvByOrder = collect(array_slice($csvRows, 1))->keyBy(1);

        foreach ($cases as $idx => [$rawFirstName, $expectedCell]) {
            $row = $csvByOrder->get("FORMULA-{$idx}");
            $this->assertNotNull($row);
            $this->assertSame('-', $row[0], 'Standalone dash placeholder must not be prefixed.');
            $this->assertSame($expectedCell, $row[3]);
            $this->assertSame('40000', $row[4]);
        }

        // XLSX verification
        $xlsxResponse = $this->actingAs($this->admin)->get($this->exportUrl('margin', 'xlsx'));
        $xlsxResponse->assertOk();
        /** @var BinaryFileResponse $file */
        $file = $xlsxResponse->baseResponse;
        $path = $file->getFile()->getPathname();

        $reader = new Reader;
        $reader->open($path);
        $xlsxRows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $xlsxRows[] = array_map(static fn (mixed $v): string => (string) $v, $row->toArray());
            }
            break;
        }
        $reader->close();
        @unlink($path);

        $xlsxByOrder = collect(array_slice($xlsxRows, 1))->keyBy(1);
        foreach ($cases as $idx => [$rawFirstName, $expectedCell]) {
            $row = $xlsxByOrder->get("FORMULA-{$idx}");
            $this->assertNotNull($row);
            $this->assertSame('-', $row[0]);
            $this->assertSame($expectedCell, $row[3]);
            $this->assertSame('40000', $row[4]);
        }
    }

    public function test_guests_and_customers_cannot_export(): void
    {
        $this->get($this->exportUrl('margin', 'csv'))->assertRedirect();

        $customer = User::factory()->create();
        $response = $this->actingAs($customer)->get($this->exportUrl('margin', 'xlsx'));
        $this->assertContains($response->getStatusCode(), [302, 403]);
        $this->assertNull($response->headers->get('Content-Disposition'));
    }

    private function exportUrl(string $tab, string $format): string
    {
        return route('cpanel.reports.finance.export', [
            'tab' => $tab,
            'format' => $format,
            'from' => self::FROM,
            'to' => self::TO,
        ]);
    }

    /**
     * @param  list<list<string>>  $dataRows
     * @param  list<string>  $expectedFirstColumn
     */
    private function assertDataRows(string $tab, array $dataRows, array $expectedFirstColumn): void
    {
        $firstColumn = array_map(static fn (array $r): string => $r[0], $dataRows);
        sort($firstColumn);
        $this->assertSame($expectedFirstColumn, $firstColumn);

        $flat = implode('|', array_merge(...$dataRows));
        $this->assertStringNotContainsString('INV-OUT', $flat);
        $this->assertStringNotContainsString('999000', $flat);

        match ($tab) {
            'promo' => $this->assertSame(['HEMAT10', '1', '0', '100000', '100000', '1'], $dataRows[0]),
            'settlement' => $this->assertSame(['komerce', 'BCA Virtual Account', '2', '150000', '0', '150000'], $dataRows[0]),
            default => null,
        };
    }

    private function paidOrder(string $number, string $invoice, string $paidAt, int $amount, int $methodId, ?int $discountId): Order
    {
        $order = Order::factory()->create([
            'number' => $number,
            'invoice_number' => $invoice,
            'price_amount' => $amount,
            'payment_method_id' => $methodId,
            'discount_id' => $discountId,
            'status' => OrderStatus::Processing,
            'payment_status' => PaymentStatus::Paid,
            'shipping_status' => ShippingStatus::Unfulfilled,
            'paid_at' => $paidAt,
            'created_at' => $paidAt,
        ]);
        OrderItem::query()->create([
            'order_id' => $order->id,
            'name' => 'Barang '.$number,
            'sku' => 'SKU-'.$number,
            'product_type' => 'product',
            'product_id' => 1,
            'quantity' => 1,
            'unit_price_amount' => $amount,
        ]);

        return $order;
    }
}
