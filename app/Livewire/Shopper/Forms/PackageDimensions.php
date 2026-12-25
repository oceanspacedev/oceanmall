<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Forms;

use App\Livewire\Shopper\SchemaFields;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

/**
 * Weight and dimensions are stored in unsigned decimal(10, 2) columns (Shopper's
 * Migration::addShippingFields()): a negative or larger number failed the
 * update with a 500. Shopper's ShippingField leaves both open.
 */
final class PackageDimensions
{
    public const float MAX = 99_999_999.99;

    private const array FIELDS = ['width_value', 'height_value', 'weight_value', 'volume_value', 'depth_value'];

    /** Hidden on screen: a screen reader says them. Shopper's are English. */
    private const array UNIT_LABELS = [
        'width_unit' => 'Satuan lebar',
        'height_unit' => 'Satuan tinggi',
        'weight_unit' => 'Satuan berat',
        'volume_unit' => 'Satuan volume',
        'depth_unit' => 'Satuan kedalaman',
    ];

    public static function limit(Schema $schema): Schema
    {
        foreach (self::FIELDS as $name) {
            foreach (SchemaFields::named($schema, $name) as $field) {
                if ($field instanceof TextInput) {
                    $field->minValue(0)->maxValue(self::MAX);

                    if ($name === 'weight_value') {
                        $field->helperText('Kosong atau 0 dihitung 1 kg saat cek ongkir.');
                    }
                }
            }
        }

        foreach (self::UNIT_LABELS as $name => $label) {
            foreach (SchemaFields::named($schema, $name) as $field) {
                $field->label($label);
            }
        }

        return $schema;
    }
}
