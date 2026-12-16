<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cpanel;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureCpanelIsStaffOnly;
use App\Support\FinanceReportService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exports `/cpanel` finance, PPN 11%, promo ROI, and settlement reports
 * as UTF-8 BOM CSV (Excel-safe) or native `.xlsx` via `openspout/openspout`.
 */
final class FinanceExportController extends Controller
{
    private const TABS = ['margin', 'ppn', 'promo', 'settlement'];

    public function __invoke(Request $request, FinanceReportService $service): Response
    {
        abort_unless(
            EnsureCpanelIsStaffOnly::userIsStaff($request->user()) && Gate::allows('finance-dashboard'),
            403,
        );

        $tab = (string) $request->query('tab', 'margin');
        if (! in_array($tab, self::TABS, true)) {
            $tab = 'margin';
        }
        $format = strtolower((string) $request->query('format', 'csv')) === 'xlsx' ? 'xlsx' : 'csv';
        $from = $this->parseDate($request->query('from'), now()->subDays(29));
        $to = $this->parseDate($request->query('to'), now());

        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }

        // Prevent OOM on unbounded multi-decade export requests.
        if ($from->diffInDays($to) > 366) {
            $from = $to->copy()->subDays(366);
        }

        [$headers, $rows] = match ($tab) {
            'ppn' => [
                ['Invoice', 'No Order', 'Tanggal Bayar', 'Pelanggan', 'DPP', 'PPN 11%', 'Total'],
                array_map(
                    static fn (array $r): array => [
                        $r['invoice_number'],
                        $r['order_number'],
                        $r['paid_at'],
                        $r['customer'],
                        $r['dpp'],
                        $r['ppn'],
                        $r['total'],
                    ],
                    $service->ppnReport($from, $to)['rows'],
                ),
            ],
            'promo' => [
                ['Kode Promo', 'Pesanan Dibayar', 'Total Diskon', 'GMV Teratribusi', 'Margin Bersih', 'Pesanan Margin Perkiraan'],
                array_map(
                    static fn (array $r): array => [
                        $r['code'],
                        $r['orders'],
                        $r['total_discount'],
                        $r['attributed_gmv'],
                        $r['net_margin'],
                        $r['unproven_orders'],
                    ],
                    $service->promoRoi($from, $to)['rows'],
                ),
            ],
            'settlement' => [
                ['Driver', 'Metode Pembayaran', 'Pesanan', 'Bruto', 'Biaya Gateway', 'Net Settlement'],
                array_map(
                    static fn (array $r): array => [
                        $r['driver'],
                        $r['method'],
                        $r['orders'],
                        $r['gross'],
                        $r['gateway_fee'],
                        $r['net_settlement'],
                    ],
                    $service->settlementAndCod($from, $to)['channels'],
                ),
            ],
            default => [
                ['Invoice', 'No Order', 'Tanggal Bayar', 'Pelanggan', 'Bruto', 'Diskon', 'Ongkir', 'PPN', 'COGS', 'Refund', 'Biaya Gateway', 'Net Revenue', 'Pendapatan Barang', 'Gross Profit', 'Margin %', 'Rincian PPN'],
                array_map(
                    static fn (array $r): array => [
                        $r['invoice_number'],
                        $r['order_number'],
                        $r['paid_at'],
                        $r['customer'],
                        $r['gross'],
                        $r['discount'],
                        $r['shipping'],
                        $r['ppn'],
                        $r['cogs'],
                        $r['refunds'],
                        $r['gateway_fee'],
                        $r['net_revenue'],
                        $r['item_revenue'],
                        $r['gross_profit'],
                        $r['margin_pct'],
                        $r['ppn_proven'] ? 'Terbukti' : 'Perkiraan: PPN tercatat dianggap di dalam harga',
                    ],
                    $service->profitAndMargin($from, $to)['rows'],
                ),
            ],
        };

        $safeRows = array_map(
            static fn (array $row): array => array_map([self::class, 'sanitizeSpreadsheetCell'], $row),
            $rows,
        );

        $filename = sprintf('oceanmall-%s-%s-to-%s.%s', $tab, $from->format('Ymd'), $to->format('Ymd'), $format);

        if ($format === 'xlsx') {
            // Write into the file tempnam() reserved so deleteFileAfterSend() removes it;
            // appending an extension here would orphan the reserved file on every export.
            $tmpPath = tempnam(sys_get_temp_dir(), 'om-finance-');
            if ($tmpPath === false) {
                throw new RuntimeException('Unable to allocate temporary file for finance export.');
            }
            $writer = new Writer;
            $writer->openToFile($tmpPath);
            $writer->addRow(Row::fromValues($headers));
            foreach ($safeRows as $row) {
                $writer->addRow(Row::fromValues($row));
            }
            $writer->close();

            return response()->download($tmpPath, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);
        }

        return response()->streamDownload(static function () use ($headers, $safeRows): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers);
            foreach ($safeRows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Neutralize spreadsheet formula triggers on user-controlled text cells
     * while leaving numbers and the standalone "-" placeholder untouched.
     */
    private static function sanitizeSpreadsheetCell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '' || $value === '-') {
            return $value;
        }

        if (preg_match('/^[\t\r=+@-]/', $value) === 1) {
            return "'".$value;
        }

        return $value;
    }

    private function parseDate(mixed $value, CarbonInterface $fallback): Carbon
    {
        if (is_string($value) && $value !== '') {
            try {
                return Carbon::parse($value)->startOfDay();
            } catch (InvalidFormatException) {
                // Fall through to the default range for malformed query strings.
            }
        }

        return Carbon::parse($fallback->toDateString());
    }
}
