<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Shopper\Core\Enum\PaymentStatus;
use Shopper\Core\Models\Order;

/**
 * Renders downloadable PDF documents for Cpanel order operations (invoices,
 * thermal labels, pick lists, packing slips) without requiring an external
 * browser or PDF binary.
 */
final class OrderDocumentPdf
{
    /** @var array{0: float, 1: float, 2: float} */
    private const TEXT_PRIMARY = [0.067, 0.094, 0.153];

    /** @var array{0: float, 1: float, 2: float} */
    private const TEXT_MUTED = [0.420, 0.447, 0.502];

    /** @var array{0: float, 1: float, 2: float} */
    private const BORDER_GRAY = [0.850, 0.870, 0.900];

    /** @var array{0: float, 1: float, 2: float} */
    private const SURFACE_GRAY = [0.953, 0.957, 0.965];

    /** @var array{0: float, 1: float, 2: float} */
    private const BLACK = [0.0, 0.0, 0.0];

    /**
     * @param  array<string, mixed>  $data
     */
    public static function invoice(array $data): string
    {
        /** @var Order $order */
        $order = $data['order'];
        $pdf = (new SimplePdfWriter)->addPage(SimplePdfWriter::A4_WIDTH, SimplePdfWriter::A4_HEIGHT);

        $left = 36.0;
        $right = SimplePdfWriter::A4_WIDTH - 36.0;
        $contentWidth = $right - $left;
        $y = 36.0;

        $storeName = (string) ($data['storeName'] ?? 'OceanMall');
        $legalName = (string) ($data['legalName'] ?? $storeName);
        $storeAddress = (string) ($data['storeAddress'] ?? '');
        $storePhone = (string) ($data['storePhone'] ?? '');
        $storeEmail = (string) ($data['storeEmail'] ?? '');
        $isPkp = (bool) ($data['isPkp'] ?? false);
        $companyNpwp = (string) ($data['companyNpwp'] ?? '');

        $pdf->text($left, $y, $storeName, 17, true, self::TEXT_PRIMARY);
        $leftY = $y + 22.0;

        if ($legalName !== '' && $legalName !== $storeName) {
            $leftY += $pdf->wrappedText($left, $leftY, 270.0, $legalName, 9.5, false, self::TEXT_MUTED);
        }
        if ($storeAddress !== '') {
            $leftY += $pdf->wrappedText($left, $leftY, 270.0, $storeAddress, 9.0, false, self::TEXT_MUTED);
        }
        if ($storePhone !== '' || $storeEmail !== '') {
            $leftY += $pdf->wrappedText($left, $leftY, 270.0, trim($storePhone.' '.$storeEmail), 9.0, false, self::TEXT_MUTED);
        }
        if ($isPkp && $companyNpwp !== '') {
            $leftY += $pdf->wrappedText($left, $leftY, 270.0, 'NPWP PKP: '.$companyNpwp, 9.0, true, self::TEXT_PRIMARY);
        }

        $invoiceLabel = (string) ($order->invoice_number ?: 'DRAFT / '.$order->number);
        $issuedAt = Carbon::parse($order->paid_at ?? $order->created_at ?? now())
            ->timezone('Asia/Jakarta')
            ->translatedFormat('d M Y H:i').' WIB';
        $paymentStatus = ($order->payment_status ?? PaymentStatus::Pending)->getLabel();

        $metaWidth = 220.0;
        $metaX = $right - $metaWidth;
        $pdf->text($metaX, $y, 'INVOICE', 15, true, self::TEXT_PRIMARY, 'right', $metaWidth);
        $pdf->text($metaX, $y + 20.0, $invoiceLabel, 11, true, self::TEXT_PRIMARY, 'right', $metaWidth);
        $pdf->text($metaX, $y + 35.0, 'Pesanan: '.$order->number, 9.0, false, self::TEXT_MUTED, 'right', $metaWidth);
        $pdf->text($metaX, $y + 47.0, 'Tanggal: '.$issuedAt, 9.0, false, self::TEXT_MUTED, 'right', $metaWidth);
        $badgeW = max(56.0, $pdf->measureText($paymentStatus, 8.0, true) + 14.0);
        $pdf->rect($right - $badgeW, $y + 60.0, $badgeW, 16.0, [0.878, 0.949, 0.996]);
        $pdf->text($right - $badgeW, $y + 64.0, $paymentStatus, 8.0, true, [0.012, 0.412, 0.631], 'center', $badgeW);

        $y = max($leftY, $y + 84.0) + 10.0;
        $pdf->line($left, $y, $right, $y, self::BORDER_GRAY, 0.8);
        $y += 14.0;

        // Buyer & Payment section
        $col1W = 310.0;
        $col2X = $left + $col1W + 24.0;
        $col2W = $right - $col2X;

        $recipientName = (string) ($order->shippingAddress?->full_name ?: $order->customer?->full_name ?: '-');
        $recipientStreet = self::street($order) ?: '-';
        $recipientArea = trim(implode(', ', array_filter([
            $order->shippingAddress?->city,
            $order->shippingAddress?->state,
            $order->shippingAddress?->postal_code,
        ])));
        $recipientPhone = (string) ($order->shippingAddress?->phone ?: '');

        $pdf->text($left, $y, 'Ditagihkan / Dikirim Kepada:', 8.5, false, self::TEXT_MUTED);
        $buyerY = $y + 13.0;
        $buyerY += $pdf->wrappedText($left, $buyerY, $col1W, $recipientName, 10.0, true, self::TEXT_PRIMARY);
        $buyerY += $pdf->wrappedText($left, $buyerY, $col1W, $recipientStreet, 9.0, false, self::TEXT_MUTED);
        if ($recipientArea !== '') {
            $buyerY += $pdf->wrappedText($left, $buyerY, $col1W, $recipientArea, 9.0, false, self::TEXT_MUTED);
        }
        if ($recipientPhone !== '') {
            $buyerY += $pdf->wrappedText($left, $buyerY, $col1W, 'Telp: '.$recipientPhone, 9.0, false, self::TEXT_MUTED);
        }

        $paymentTitle = (string) ($order->paymentMethod?->title ?: 'Manual');
        $pdf->text($col2X, $y, 'Metode Pembayaran:', 8.5, false, self::TEXT_MUTED);
        $methodY = $y + 13.0 + $pdf->wrappedText($col2X, $y + 13.0, $col2W, $paymentTitle, 10.0, true, self::TEXT_PRIMARY);

        $y = max($buyerY, $methodY) + 14.0;

        // Items table
        $colName = 215.0;
        $colSku = 88.0;
        $colQty = 40.0;
        $colUnit = 90.0;
        $colSub = $contentWidth - $colName - $colSku - $colQty - $colUnit;

        $drawHeader = static function (float $top) use ($pdf, $left, $right, $colName, $colSku, $colQty, $colUnit, $colSub): float {
            $pdf->rect($left, $top, $right - $left, 22.0, self::SURFACE_GRAY);
            $x = $left + 6.0;
            $pdf->text($x, $top + 6.5, 'Produk', 8.5, true, self::TEXT_PRIMARY);
            $x += $colName;
            $pdf->text($x, $top + 6.5, 'SKU', 8.5, true, self::TEXT_PRIMARY);
            $x += $colSku;
            $pdf->text($x, $top + 6.5, 'Qty', 8.5, true, self::TEXT_PRIMARY, 'right', $colQty - 6.0);
            $x += $colQty;
            $pdf->text($x, $top + 6.5, 'Harga Satuan', 8.5, true, self::TEXT_PRIMARY, 'right', $colUnit - 6.0);
            $x += $colUnit;
            $pdf->text($x, $top + 6.5, 'Subtotal', 8.5, true, self::TEXT_PRIMARY, 'right', $colSub - 8.0);
            $pdf->line($left, $top + 22.0, $right, $top + 22.0, self::BORDER_GRAY, 0.8);

            return $top + 22.0;
        };

        $y = $drawHeader($y);

        foreach ($order->items as $item) {
            $nameLines = $pdf->wrapText((string) $item->name, $colName - 10.0, 9.0);
            $skuLines = $pdf->wrapText((string) ($item->sku ?: '-'), $colSku - 8.0, 8.5);
            $lineCount = max(count($nameLines), count($skuLines), 1);
            $rowHeight = ($lineCount * 12.5) + 10.0;

            if ($y + $rowHeight > SimplePdfWriter::A4_HEIGHT - 60.0) {
                $pdf->addPage(SimplePdfWriter::A4_WIDTH, SimplePdfWriter::A4_HEIGHT);
                $y = $drawHeader(36.0);
            }

            $x = $left + 6.0;
            foreach ($nameLines as $idx => $line) {
                $pdf->text($x, $y + 5.5 + ($idx * 12.5), $line, 9.0, false, self::TEXT_PRIMARY);
            }
            $x += $colName;
            foreach ($skuLines as $idx => $line) {
                $pdf->text($x, $y + 5.5 + ($idx * 12.5), $line, 8.5, false, self::TEXT_MUTED);
            }
            $x += $colSku;
            $pdf->text($x, $y + 5.5, (string) $item->quantity, 9.0, false, self::TEXT_PRIMARY, 'right', $colQty - 6.0);
            $x += $colQty;
            $currency = (string) ($order->currency_code ?: 'IDR');
            $unitPrice = self::money((int) $item->unit_price_amount, $currency);
            $lineTotal = self::money((int) $item->unit_price_amount * (int) $item->quantity, $currency);
            $pdf->text($x, $y + 5.5, $unitPrice, 9.0, false, self::TEXT_PRIMARY, 'right', $colUnit - 6.0);
            $x += $colUnit;
            $pdf->text($x, $y + 5.5, $lineTotal, 9.0, false, self::TEXT_PRIMARY, 'right', $colSub - 8.0);

            $y += $rowHeight;
            $pdf->line($left, $y, $right, $y, self::BORDER_GRAY, 0.5);
        }

        $y += 14.0;
        $currency = (string) ($order->currency_code ?: 'IDR');
        $totalsHeight = 120.0;
        if ($y + $totalsHeight > SimplePdfWriter::A4_HEIGHT - 40.0) {
            $pdf->addPage(SimplePdfWriter::A4_WIDTH, SimplePdfWriter::A4_HEIGHT);
            $y = 40.0;
        }

        $totW = 250.0;
        $totX = $right - $totW;
        $valW = 110.0;
        $valX = $right - $valW;

        $drawTotalRow = static function (string $label, string $value, bool $bold = false, ?array $labelColor = null) use ($pdf, &$y, $totX, $valX, $valW): void {
            $pdf->text($totX, $y, $label, $bold ? 10.5 : 9.0, $bold, $labelColor ?? self::TEXT_MUTED);
            $pdf->text($valX, $y, $value, $bold ? 10.5 : 9.0, $bold, self::TEXT_PRIMARY, 'right', $valW);
            $y += $bold ? 18.0 : 15.0;
        };

        $drawTotalRow('Subtotal Produk', self::money((int) ($data['itemsSubtotal'] ?? 0), $currency));
        if ((int) ($data['discountAmount'] ?? 0) > 0) {
            $drawTotalRow('Diskon Promo', '-'.self::money((int) $data['discountAmount'], $currency));
        }
        $drawTotalRow('Ongkos Kirim', self::money((int) ($data['shippingAmount'] ?? 0), $currency));
        if ((int) ($data['taxOnTop'] ?? 0) > 0) {
            $drawTotalRow('PPN', self::money((int) $data['taxOnTop'], $currency));
        }
        if ($isPkp) {
            $drawTotalRow('DPP (Dasar Pengenaan Pajak)', self::money((int) ($data['dpp'] ?? 0), $currency));
            $drawTotalRow('PPN 11% (Inklusif)', self::money((int) ($data['ppn'] ?? 0), $currency));
        }

        $pdf->line($totX, $y + 2.0, $right, $y + 2.0, self::TEXT_PRIMARY, 1.0);
        $y += 8.0;
        $drawTotalRow('Total Tagihan', self::money((int) ($data['grandTotal'] ?? 0), $currency), true, self::TEXT_PRIMARY);

        $refunded = (int) ($data['refundedTotal'] ?? 0);
        if ($refunded > 0) {
            $drawTotalRow('Total Refund Disetujui', '-'.self::money($refunded, $currency));
            if (($data['netPaid'] ?? null) !== null) {
                $drawTotalRow('Net Dibayar', self::money((int) $data['netPaid'], $currency), true, self::TEXT_PRIMARY);
            }
        }

        return $pdf->output();
    }

    /**
     * @param  iterable<int, array<string, mixed>>  $shipmentPresentations
     */
    public static function thermalLabels(Order $order, iterable $shipmentPresentations): string
    {
        $entries = [];
        foreach ($shipmentPresentations as $shipment) {
            $entries[] = ['order' => $order, 'shipment' => $shipment];
        }

        return self::bulkLabels($entries);
    }

    /**
     * @param  iterable<int, array{order: Order, shipment: array<string, mixed>}>  $labels
     */
    public static function bulkLabels(iterable $labels): string
    {
        $pdf = new SimplePdfWriter;

        foreach ($labels as $entry) {
            /** @var Order $order */
            $order = $entry['order'];
            /** @var array<string, mixed> $shipment */
            $shipment = $entry['shipment'];

            $barcodeValue = trim((string) (($shipment['awb'] ?? '') ?: ($shipment['tracking_number'] ?? '')));
            if ($barcodeValue === '') {
                continue;
            }

            $pdf->addPage(SimplePdfWriter::THERMAL_WIDTH, SimplePdfWriter::THERMAL_HEIGHT);
            self::renderThermalLabelPage($pdf, $order, $shipment, $barcodeValue);
        }

        return $pdf->output();
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @param  Collection<int, Order>  $skipped
     * @param  list<array{inventory_id: int|null, name: string, items: list<array{name: string, sku: string, qty: int, orders: list<string>}>, bundles: list<array{name: string, sku: string, qty: int, contents: list<string>, orders: list<string>}>}>  $warehouses
     */
    public static function pickList(
        Collection $orders,
        Collection $skipped,
        array $warehouses,
        CarbonInterface $generatedAt,
    ): string {
        $pdf = (new SimplePdfWriter)->addPage(SimplePdfWriter::A4_WIDTH, SimplePdfWriter::A4_HEIGHT);
        $left = 36.0;
        $right = SimplePdfWriter::A4_WIDTH - 36.0;
        $contentWidth = $right - $left;
        $y = 36.0;

        $pdf->text($left, $y, 'Pick List Pengambilan Barang Gudang', 15, true, self::TEXT_PRIMARY);
        $y += 20.0;
        $pdf->text($left, $y, sprintf('Dicetak: %s | Total Pesanan: %d', $generatedAt->translatedFormat('d M Y H:i'), $orders->count()), 9.5, false, self::TEXT_MUTED);
        $y += 16.0;

        if ($skipped->isNotEmpty()) {
            $skipMsg = 'Tidak dimasukkan karena dibatalkan, sudah selesai, atau belum dibayar: '.$skipped->pluck('number')->implode(', ');
            $y += $pdf->wrappedText($left, $y, $contentWidth, $skipMsg, 9.0, false, [0.725, 0.110, 0.110]);
            $y += 8.0;
        }

        $colIdx = 28.0;
        $colSku = 90.0;
        $colName = 205.0;
        $colQty = 55.0;
        $colOrders = $contentWidth - $colIdx - $colSku - $colName - $colQty;
        $pickColumns = ['#', 'SKU', 'Nama Produk', 'Qty', 'Nomor Pesanan'];
        $bundleColumns = ['#', 'SKU Paket', 'Paket dan isi per paket', 'Rakit', 'Nomor Pesanan'];

        /** @param list<string> $labels */
        $drawHeader = static function (float $top, array $labels) use ($pdf, $left, $right, $colIdx, $colSku, $colName, $colQty): float {
            $pdf->rect($left, $top, $right - $left, 20.0, self::SURFACE_GRAY, self::BORDER_GRAY, 0.6);
            $x = $left + 5.0;
            $pdf->text($x, $top + 5.5, $labels[0], 8.5, true);
            $x += $colIdx;
            $pdf->text($x, $top + 5.5, $labels[1], 8.5, true);
            $x += $colSku;
            $pdf->text($x, $top + 5.5, $labels[2], 8.5, true);
            $x += $colName;
            $pdf->text($x, $top + 5.5, $labels[3], 8.5, true, self::TEXT_PRIMARY, 'center', $colQty - 6.0);
            $x += $colQty;
            $pdf->text($x, $top + 5.5, $labels[4], 8.5, true);

            return $top + 20.0;
        };

        /**
         * One row: the name cell may carry a list under the name (a bundle's
         * contents), each entry of which may open a page (self::row()).
         *
         * @param  list<string>  $listed
         * @param  list<string>  $labels
         */
        $drawRow = static function (float $y, int $number, string $sku, string $name, array $listed, int $qty, array $orders, array $labels) use ($pdf, $left, $contentWidth, $colIdx, $colSku, $colName, $colQty, $colOrders, $drawHeader): float {
            $nameLines = $pdf->wrapText($name, $colName - 10.0, 8.5);
            $listLines = [];
            foreach ($listed as $entry) {
                foreach ($pdf->wrapText($entry, $colName - 20.0, 8.5) as $i => $line) {
                    $listLines[] = [$i === 0, $line];
                }
            }
            $skuLines = $pdf->wrapText($sku, $colSku - 8.0, 8.5);
            $orderLines = $pdf->wrapText(implode(', ', array_unique($orders)), $colOrders - 8.0, 8.5);
            $xSku = $left + 5.0 + $colIdx;
            $xName = $xSku + $colSku;
            $xQty = $xName + $colName;
            $lines = [];

            for ($i = 0, $count = max(count($nameLines) + count($listLines), count($skuLines), count($orderLines), 1); $i < $count; $i++) {
                $entry = $listLines[$i - count($nameLines)] ?? null;
                $lines[] = ['height' => 11.5, 'opens' => $entry !== null && $entry[0], 'draw' => static function (float $top) use ($pdf, $i, $number, $qty, $skuLines, $nameLines, $entry, $orderLines, $left, $xSku, $xName, $xQty, $colQty): void {
                    $top += 4.5;
                    if ($i === 0) {
                        $pdf->text($left + 5.0, $top, (string) $number, 8.5);
                        $pdf->text($xQty, $top, (string) $qty, 9.0, true, self::TEXT_PRIMARY, 'center', $colQty - 6.0);
                    }
                    if (isset($skuLines[$i])) {
                        $pdf->text($xSku, $top, $skuLines[$i], 8.5, false, self::TEXT_MUTED);
                    }
                    if (isset($nameLines[$i])) {
                        $pdf->text($xName, $top, $nameLines[$i], 8.5);
                    } elseif ($entry !== null) {
                        if ($entry[0]) {
                            $pdf->text($xName + 2.0, $top, '-', 8.5);
                        }
                        $pdf->text($xName + 10.0, $top, $entry[1], 8.5);
                    }
                    if (isset($orderLines[$i])) {
                        $pdf->text($xQty + $colQty, $top, $orderLines[$i], 8.5);
                    }
                }];
            }

            return self::row($pdf, $y, $left, $contentWidth, $lines, static function () use ($pdf, $drawHeader, $labels): float {
                $pdf->addPage(SimplePdfWriter::A4_WIDTH, SimplePdfWriter::A4_HEIGHT);

                return $drawHeader(36.0, $labels);
            });
        };

        if ($warehouses === []) {
            $pdf->text($left, $y + 6.0, 'Tidak ada barang yang siap diambil.', 10.0, false, self::TEXT_MUTED);

            return $pdf->output();
        }

        foreach ($warehouses as $warehouse) {
            if ($y + 52.0 > SimplePdfWriter::A4_HEIGHT - 40.0) {
                $pdf->addPage(SimplePdfWriter::A4_WIDTH, SimplePdfWriter::A4_HEIGHT);
                $y = 36.0;
            }

            $pdf->text($left, $y + 4.0, (string) $warehouse['name'], 11.5, true, self::TEXT_PRIMARY);
            $y += 22.0;
            $y = $drawHeader($y, $pickColumns);

            foreach ($warehouse['items'] as $idx => $item) {
                $y = $drawRow($y, $idx + 1, (string) $item['sku'], (string) $item['name'], [], (int) $item['qty'], $item['orders'], $pickColumns);
            }

            if ($warehouse['bundles'] !== []) {
                if ($y + 80.0 > SimplePdfWriter::A4_HEIGHT - 40.0) {
                    $pdf->addPage(SimplePdfWriter::A4_WIDTH, SimplePdfWriter::A4_HEIGHT);
                    // On a page of its own the section still says whose bench it is.
                    $pdf->text($left, 40.0, $warehouse['name'].' (lanjutan)', 11.5, true, self::TEXT_PRIMARY);
                    $y = 58.0;
                } else {
                    $y += 12.0;
                }

                $pdf->text($left, $y, 'Rakit paket', 10.0, true, self::TEXT_PRIMARY);
                $pdf->text($left + 70.0, $y + 1.5, 'Barang di atas sudah termasuk isi paket ini. Rakit sebelum dikemas.', 8.5, false, self::TEXT_MUTED);
                $y += 16.0;
                $y = $drawHeader($y, $bundleColumns);

                foreach ($warehouse['bundles'] as $idx => $bundle) {
                    $y = $drawRow($y, $idx + 1, (string) $bundle['sku'], (string) $bundle['name'], $bundle['contents'], (int) $bundle['qty'], $bundle['orders'], $bundleColumns);
                }
            }

            $y += 14.0;
        }

        return $pdf->output();
    }

    /**
     * @param  list<array<string, mixed>>  $shipments
     * @param  array<int, list<string>>  $contents  order item id => what a bundle line holds, per component: per bundle and in total (BundleContentsText)
     */
    public static function packingSlip(Order $order, array $shipments = [], array $contents = []): string
    {
        $pdf = (new SimplePdfWriter)->addPage(SimplePdfWriter::A4_WIDTH, SimplePdfWriter::A4_HEIGHT);
        $left = 36.0;
        $right = SimplePdfWriter::A4_WIDTH - 36.0;
        $contentWidth = $right - $left;
        $y = 36.0;

        $storeName = (string) (shopper_setting('name') ?: config('app.name', 'OceanMall'));
        $pdf->text($left, $y, $storeName, 16, true, self::TEXT_PRIMARY);
        $pdf->text($left, $y + 21.0, 'SLIP PENGEMASAN', 10.0, true, self::TEXT_MUTED);

        $pdf->text($right - 200.0, $y, 'Pesanan: #'.$order->number, 10.5, true, self::TEXT_PRIMARY, 'right', 200.0);
        $pdf->text($right - 200.0, $y + 15.0, 'Tanggal: '.($order->created_at?->translatedFormat('d M Y H:i') ?? '-'), 9.0, false, self::TEXT_MUTED, 'right', 200.0);

        $y += 42.0;
        $pdf->line($left, $y, $right, $y, self::TEXT_PRIMARY, 1.2);
        $y += 12.0;

        $receiverName = (string) ($order->shippingAddress?->full_name ?: ($order->customer?->full_name ?? 'Pelanggan'));
        $receiverLine = sprintf(
            'Penerima: %s - %s, %s %s (%s)',
            $receiverName,
            self::street($order),
            (string) ($order->shippingAddress?->city ?? ''),
            (string) ($order->shippingAddress?->postal_code ?? ''),
            (string) ($order->shippingAddress?->phone ?: '-'),
        );
        $y += $pdf->wrappedText($left, $y, $contentWidth, $receiverLine, 9.5, false, self::TEXT_PRIMARY);
        $y += 10.0;

        $colItem = 270.0;
        $colSku = 120.0;
        $colQty = 60.0;
        $colCheck = $contentWidth - $colItem - $colSku - $colQty;
        $contentIndent = 18.0;

        $drawHeader = static function (float $top) use ($pdf, $left, $right, $colItem, $colSku, $colQty): float {
            $pdf->rect($left, $top, $right - $left, 20.0, self::SURFACE_GRAY, self::BORDER_GRAY, 0.6);
            $x = $left + 6.0;
            $pdf->text($x, $top + 5.5, 'Item', 9.0, true);
            $x += $colItem;
            $pdf->text($x, $top + 5.5, 'SKU', 9.0, true);
            $x += $colSku;
            $pdf->text($x, $top + 5.5, 'Qty', 9.0, true, self::TEXT_PRIMARY, 'center', $colQty - 6.0);
            $x += $colQty;
            $pdf->text($x, $top + 5.5, 'Cek', 9.0, true);

            return $top + 20.0;
        };

        $y = $drawHeader($y);

        foreach ($order->items as $item) {
            $nameLines = $pdf->wrapText((string) $item->name, $colItem - 10.0, 9.0);
            $skuLines = $pdf->wrapText((string) ($item->sku ?: '-'), $colSku - 8.0, 9.0);
            $x = $left + 6.0;
            $lines = [];

            for ($i = 0, $count = max(count($nameLines), count($skuLines), 1); $i < $count; $i++) {
                $lines[] = ['height' => 12.0, 'opens' => false, 'draw' => static function (float $top) use ($pdf, $i, $item, $nameLines, $skuLines, $x, $colItem, $colSku, $colQty): void {
                    $top += 4.5;
                    if (isset($nameLines[$i])) {
                        $pdf->text($x, $top, $nameLines[$i], 9.0);
                    }
                    if (isset($skuLines[$i])) {
                        $pdf->text($x + $colItem, $top, $skuLines[$i], 9.0, false, self::TEXT_MUTED);
                    }
                    if ($i === 0) {
                        $pdf->text($x + $colItem + $colSku, $top, (string) $item->quantity, 9.5, true, self::TEXT_PRIMARY, 'center', $colQty - 6.0);
                        $pdf->text($x + $colItem + $colSku + $colQty, $top, '[   ]', 9.0, false, self::TEXT_MUTED);
                    }
                }];
            }

            // The label stands on a line of its own above the contents ("Isi
            // per paket:" is wider than the indent) and opens a page with
            // the first component; each later component may open one.
            foreach ($contents[$item->id] ?? [] as $n => $component) {
                if ($n === 0) {
                    $lines[] = ['height' => 11.0, 'opens' => true, 'draw' => static function (float $top) use ($pdf, $x): void {
                        $pdf->text($x, $top + 5.5, 'Isi per paket:', 8.5);
                    }];
                }
                foreach ($pdf->wrapText($component, $colItem - 10.0 - $contentIndent, 8.5) as $i => $line) {
                    $lines[] = ['height' => 11.0, 'opens' => $n > 0 && $i === 0, 'draw' => static function (float $top) use ($pdf, $x, $contentIndent, $line): void {
                        $pdf->text($x + $contentIndent, $top + 5.5, $line, 8.5);
                    }];
                }
            }

            $y = self::row($pdf, $y, $left, $contentWidth, $lines, static function () use ($pdf, $drawHeader): float {
                $pdf->addPage(SimplePdfWriter::A4_WIDTH, SimplePdfWriter::A4_HEIGHT);

                return $drawHeader(36.0);
            });
        }

        return $pdf->output();
    }

    /**
     * Draws a table row line by line from $y and returns where it ends. A row
     * the page has no room left for starts a new page, as a whole; one taller
     * than a page is cut across pages where an entry opens (a bundle's
     * component), or where the page ends when no entry fits on one. No line
     * is drawn below the margin; each piece gets its own border and each new
     * page the table's header.
     *
     * @param  list<array{height: float, opens: bool, draw: Closure(float): void}>  $lines  Each line's height, whether a page may start at it, and what it draws below a top
     * @param  Closure(): float  $newPage  Adds a page with the table's header and returns where its rows start
     */
    private static function row(SimplePdfWriter $pdf, float $y, float $left, float $width, array $lines, Closure $newPage): float
    {
        // The border is stroked centred on the row's edge: its outer half
        // stays above the 40 pt margin too.
        $border = 0.5;
        $bottom = SimplePdfWriter::A4_HEIGHT - 40.0 - $border / 2;
        $fresh = false;

        while (true) {
            $fit = 0;
            $height = 8.0;
            while ($fit < count($lines) && $y + $height + $lines[$fit]['height'] <= $bottom) {
                $height += $lines[$fit]['height'];
                $fit++;
            }

            if ($fit < count($lines) && ! $fresh) {
                $y = $newPage();
                $fresh = true;

                continue;
            }

            $cut = $fit;
            if ($cut < count($lines)) {
                while ($cut > 0 && ! $lines[$cut]['opens']) {
                    $cut--;
                }
                $cut = $cut > 0 ? $cut : max(1, $fit);
            }

            $piece = array_slice($lines, 0, $cut);
            $height = 8.0 + array_sum(array_column($piece, 'height'));
            $pdf->rect($left, $y, $width, $height, null, self::BORDER_GRAY, $border);
            $top = $y;
            foreach ($piece as $line) {
                $line['draw']($top);
                $top += $line['height'];
            }

            if ($cut === count($lines)) {
                return $y + $height;
            }

            $lines = array_slice($lines, $cut);
            $y = $newPage();
        }
    }

    /**
     * @param  array<string, mixed>  $shipment
     */
    private static function renderThermalLabelPage(SimplePdfWriter $pdf, Order $order, array $shipment, string $barcodeValue): void
    {
        $pad = 16.0;
        $innerW = SimplePdfWriter::THERMAL_WIDTH - ($pad * 2.0);
        $innerX = $pad + 8.0;
        $textW = $innerW - 16.0;
        $boxBottom = SimplePdfWriter::THERMAL_HEIGHT - $pad;

        // Outer label border
        $pdf->rect($pad, $pad, $innerW, $boxBottom - $pad, null, self::BLACK, 1.4);

        // Header: carrier + service badge
        $y = $pad + 8.0;
        $carrier = strtoupper((string) ($shipment['carrier'] ?? 'COURIER'));
        $service = strtoupper((string) ($shipment['service'] ?? 'REG'));
        $badgeW = min(90.0, max(44.0, $pdf->measureText($service, 9.5, true) + 12.0));
        $pdf->text($innerX, $y + 2.0, $carrier, 12.0, true, self::BLACK);
        $pdf->rect($pad + $innerW - 8.0 - $badgeW, $y, $badgeW, 18.0, null, self::BLACK, 1.2);
        $pdf->text($pad + $innerW - 8.0 - $badgeW, $y + 4.0, $service, 9.5, true, self::BLACK, 'center', $badgeW);

        $y += 24.0;
        $pdf->line($pad, $y, $pad + $innerW, $y, self::BLACK, 1.2);
        $y += 8.0;

        // Barcode + AWB
        $barcodeW = min($textW, 220.0);
        $barcodeX = $pad + (($innerW - $barcodeW) / 2.0);
        $pdf->barcodeCode128($barcodeX, $y, $barcodeW, 38.0, $barcodeValue);
        $y += 42.0;
        $pdf->text($innerX, $y, $barcodeValue, 11.0, true, self::BLACK, 'center', $textW, true);
        $y += 17.0;
        $pdf->line($pad, $y, $pad + $innerW, $y, self::BLACK, 1.2);
        $y += 7.0;

        // COD Banner if applicable
        $codAmount = (int) ($shipment['cod_amount'] ?? 0);
        if ($codAmount > 0) {
            $codText = 'COD: '.self::money($codAmount, (string) ($order->currency_code ?: 'IDR'));
            $pdf->rect($innerX, $y, $textW, 18.0, null, self::BLACK, 1.2);
            $pdf->text($innerX, $y + 4.0, $codText, 9.5, true, self::BLACK, 'center', $textW);
            $y += 24.0;
        }

        // Order metadata strip
        $orderNo = '#'.$order->number;
        $doNo = (string) ($shipment['delivery_order_no'] ?? '');
        $metaLine = $doNo !== '' ? "Order: {$orderNo} | DO: {$doNo}" : "Order: {$orderNo}";
        $pdf->text($innerX, $y, $metaLine, 8.0, true, self::BLACK);
        $y += 13.0;
        $pdf->line($pad, $y, $pad + $innerW, $y, self::BLACK, 0.8);
        $y += 7.0;

        // Address grid (Pengirim / Penerima)
        $colW = ($textW - 10.0) / 2.0;
        $col2X = $innerX + $colW + 10.0;

        $pdf->text($innerX, $y, 'PENGIRIM:', 7.5, true, self::BLACK);
        $pdf->text($col2X, $y, 'PENERIMA:', 7.5, true, self::BLACK);
        $addrTop = $y + 10.0;

        $shipperY = $addrTop;
        $shipperY += $pdf->wrappedText($innerX, $shipperY, $colW, (string) ($shipment['shipper_name'] ?? 'OceanMall'), 8.0, true, self::BLACK, 10.0);
        $shipperY += $pdf->wrappedText($innerX, $shipperY, $colW, (string) ($shipment['shipper_address'] ?? ''), 7.5, false, self::BLACK, 9.5);
        if (! empty($shipment['shipper_phone'])) {
            $shipperY += $pdf->wrappedText($innerX, $shipperY, $colW, 'Telp: '.$shipment['shipper_phone'], 7.5, false, self::BLACK, 9.5);
        }

        $receiverY = $addrTop;
        $receiverY += $pdf->wrappedText($col2X, $receiverY, $colW, (string) ($shipment['receiver_name'] ?? 'Pelanggan'), 8.0, true, self::BLACK, 10.0);
        $receiverText = trim((string) ($shipment['receiver_address'] ?? '')).' ('.trim((string) ($shipment['receiver_phone'] ?? '-')).')';
        $receiverY += $pdf->wrappedText($col2X, $receiverY, $colW, $receiverText, 7.5, false, self::BLACK, 9.5);

        $gridBottom = max($shipperY, $receiverY) + 4.0;
        $pdf->line($innerX + $colW + 5.0, $y - 2.0, $innerX + $colW + 5.0, $gridBottom, self::BLACK, 0.6);
        $y = $gridBottom;
        $pdf->line($pad, $y, $pad + $innerW, $y, self::BLACK, 0.8);
        $y += 7.0;

        // Item list inside remaining vertical budget
        $qtyW = 32.0;
        $prodW = $textW - $qtyW;
        $pdf->rect($innerX, $y, $textW, 14.0, self::SURFACE_GRAY, self::BLACK, 0.6);
        $pdf->text($innerX + 4.0, $y + 3.0, 'Produk', 7.5, true, self::BLACK);
        $pdf->text($innerX + $prodW, $y + 3.0, 'Qty', 7.5, true, self::BLACK, 'center', $qtyW);
        $y += 14.0;

        $lines = (array) ($shipment['lines'] ?? []);
        $maxItemY = $boxBottom - 10.0;

        foreach ($lines as $idx => $line) {
            if ($y + 14.0 > $maxItemY) {
                $remaining = count($lines) - $idx;
                $pdf->text($innerX + 4.0, $y + 2.0, sprintf('... +%d item lainnya', $remaining), 7.5, true, self::TEXT_MUTED);
                break;
            }

            $nameLines = $pdf->wrapText((string) ($line['name'] ?? 'Item'), $prodW - 8.0, 7.5);
            $nameLines = array_slice($nameLines, 0, 2);
            $rowH = max(13.0, (count($nameLines) * 9.5) + 4.0);

            if ($y + $rowH > $maxItemY) {
                break;
            }

            $pdf->rect($innerX, $y, $textW, $rowH, null, self::BLACK, 0.5);
            foreach ($nameLines as $i => $txt) {
                $pdf->text($innerX + 4.0, $y + 2.5 + ($i * 9.5), $txt, 7.5, false, self::BLACK);
            }
            $pdf->text($innerX + $prodW, $y + 2.5, (string) ($line['qty'] ?? 1), 7.5, true, self::BLACK, 'center', $qtyW);
            $y += $rowH;
        }
    }

    private static function money(int $amount, string $currency): string
    {
        return CustomerMoney::format($amount, $currency);
    }

    /** The street and the detail the courier needs ("Lantai 3, ruang 301"). */
    private static function street(Order $order): string
    {
        return implode(', ', array_filter([
            $order->shippingAddress?->street_address,
            $order->shippingAddress?->street_address_plus,
        ]));
    }
}
