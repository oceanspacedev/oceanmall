<?php

declare(strict_types=1);

namespace Tests\Unit\Shipping;

use App\Shipping\PinPointInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PinPointInputTest extends TestCase
{
    /**
     * @param  array{mixed, mixed}  $typed
     * @param  array{?string, ?string}  $read
     */
    #[DataProvider('entries')]
    public function test_it_reads_what_staff_type_or_paste(array $typed, array $read): void
    {
        $this->assertSame(
            ['latitude' => $read[0], 'longitude' => $read[1]],
            PinPointInput::read($typed[0], $typed[1]),
        );
    }

    /**
     * @return array<string, array{array{mixed, mixed}, array{?string, ?string}}>
     */
    public static function entries(): array
    {
        return [
            'decimal degrees' => [['-6.711405223025708', '108.544611732397'], ['-6.711405223025708', '108.544611732397']],
            'numbers, as a loaded form holds them' => [[-6.71141, 108.54461], ['-6.71141', '108.54461']],
            'decimal commas' => [['-6,7114', '108,5446'], ['-6.7114', '108.5446']],
            'spaces around' => [['  -6.7114 ', "108.5446\n"], ['-6.7114', '108.5446']],
            'a typographic minus' => [['−6.7114', '108.5446'], ['-6.7114', '108.5446']],
            'degree signs' => [['-6.7114°', '108.5446°'], ['-6.7114', '108.5446']],
            'both empty' => [['', null], [null, null]],
            'only one filled' => [['-6.7114', ''], ['-6.7114', null]],

            'a pair from Google Maps in the latitude' => [['-6.711405223025708, 108.544611732397', null], ['-6.711405223025708', '108.544611732397']],
            'a pair in the longitude' => [[null, '-6.7114, 108.5446'], ['-6.7114', '108.5446']],
            'a pair replaces the other field' => [['-6.7114, 108.5446', '1'], ['-6.7114', '108.5446']],
            'a pair without a space' => [['-6.7114,108.5446', ''], ['-6.7114', '108.5446']],
            'a pair split by a space or a semicolon' => [['-6.7114 108.5446', '-6.7114; 108.5446'], ['-6.7114', '108.5446']],
            'a pair in brackets' => [['(-6.7114, 108.5446)', ''], ['-6.7114', '108.5446']],
            'a pair with decimal commas' => [['-6,7114, 108,5446', ''], ['-6.7114', '108.5446']],
            'one decimal comma is not a pair' => [['-6,108', ''], ['-6.108', null]],

            // Left as typed: the form's rules refuse it, in the field it was typed into.
            'degrees, minutes and seconds' => [['6°42\'41.1"S', ' 108°32\'40.6"E '], ['6°42\'41.1"S', '108°32\'40.6"E']],
            'words' => [['Jl. Tuparev', '108.5446'], ['Jl. Tuparev', '108.5446']],
            'three numbers' => [['-6.7114, 108.5446, 12', ''], ['-6.7114, 108.5446, 12', null]],
            'two decimal points' => [['-6.71.14', '108.5446'], ['-6.71.14', '108.5446']],
        ];
    }
}
