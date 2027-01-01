<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\SimplePdfWriter;
use PHPUnit\Framework\TestCase;

/**
 * wrapText() hands back lines already converted for the PDF font; text()
 * converted them a second time as if they were UTF-8 and dropped "×" and
 * "é" from every wrapped line.
 */
final class SimplePdfWriterTest extends TestCase
{
    public function test_a_wrapped_line_keeps_letters_outside_ascii(): void
    {
        $pdf = (new SimplePdfWriter)->addPage();
        $pdf->wrappedText(36.0, 36.0, 400.0, 'Isi: 2 × Case Clear, Café', 9.0);

        $this->assertStringContainsString("(Isi: 2 \xD7 Case Clear, Caf\xE9)", $pdf->output());
    }

    public function test_a_wrapped_line_measures_as_wide_as_the_same_text_unwrapped(): void
    {
        $pdf = new SimplePdfWriter;
        [$line] = $pdf->wrapText('2 × Café', 400.0, 9.0);

        $this->assertSame($pdf->measureText('2 × Café', 9.0), $pdf->measureText($line, 9.0));
    }

    /** The pick list printed "RAPA-AR-TEMPERE" over "D-GLASS-31": a picker reads the SKU in pieces it has. */
    public function test_a_sku_wider_than_its_column_breaks_after_a_hyphen(): void
    {
        $pdf = new SimplePdfWriter;
        $sku = 'RAPA-AR-TEMPERED-GLASS-31';
        $width = $pdf->measureText('RAPA-AR-TEMPERE', 9.0);

        $lines = $pdf->wrapText($sku, $width, 9.0);

        $this->assertSame($sku, implode('', $lines));
        $this->assertGreaterThan(1, count($lines));
        foreach ($lines as $i => $line) {
            $this->assertLessThanOrEqual($width, $pdf->measureText($line, 9.0));
            if ($i < count($lines) - 1) {
                $this->assertStringEndsWith('-', $line, 'Line '.$i.' of '.json_encode($lines));
            }
        }
    }

    public function test_a_part_wider_than_its_column_still_breaks_where_it_must(): void
    {
        $pdf = new SimplePdfWriter;
        $width = $pdf->measureText('TEMPERED', 9.0);

        $lines = $pdf->wrapText('AR-TEMPEREDGLASS31', $width, 9.0);

        $this->assertSame('AR-TEMPEREDGLASS31', implode('', $lines));
        foreach ($lines as $line) {
            $this->assertLessThanOrEqual($width, $pdf->measureText($line, 9.0));
        }
    }
}
