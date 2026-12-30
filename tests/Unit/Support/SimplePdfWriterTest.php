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
}
