<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Forms;

use App\Livewire\Shopper\SchemaFields;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Shopper\Core\Enum\Dimension\Weight;

/**
 * Weight and dimensions are stored in unsigned decimal(10, 2) columns (Shopper's
 * Migration::addShippingFields()): a negative or larger number failed the
 * update with a 500. Shopper's ShippingField leaves both open.
 */
final class PackageDimensions
{
    public const float MAX = 99_999_999.99;

    private const array FIELDS = ['width_value', 'height_value', 'weight_value', 'volume_value', 'depth_value'];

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

        return $schema;
    }

    /**
     * "1.500" gram is one and a half kilogram to an Indonesian. The number field read
     * 1.5 gram, and the courier quoted its smallest weight. Kilograms keep their decimals.
     *
     * @param  array<string, mixed>|null  $data
     * @return array<string, mixed>|null
     */
    public static function readWeight(?array $data): ?array
    {
        $typed = $data['weight_value'] ?? null;
        $unit = $data['weight_unit'] ?? null;

        if (is_string($typed)
            && ($unit === Weight::G || $unit === Weight::G->value)
            && preg_match('/^[1-9]\d{0,2}(\.\d{3})+$/', trim($typed)) === 1) {
            $data['weight_value'] = str_replace('.', '', trim($typed));
        }

        return $data;
    }
}
