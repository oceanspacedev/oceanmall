<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Forms;

use Filament\Forms\Components\Field;
use Filament\Forms\Components\TextInput;

/**
 * Stock quantities are stored in integer columns (inventory history quantity
 * and old_quantity, security_stock), which hold at most 2,147,483,647 on SQLite,
 * PostgreSQL and MySQL alike. A larger number failed the insert with a 500.
 */
final class StockQuantity
{
    public const int MAX = 2_147_483_647;

    /**
     * A whole number from 0 (or from -MAX for an adjustment) up to MAX.
     */
    public static function limit(Field $field, bool $signed = false): Field
    {
        if ($field instanceof TextInput) {
            $field->integer()->minValue($signed ? -self::MAX : 0)->maxValue(self::MAX);
        }

        return $field;
    }
}
