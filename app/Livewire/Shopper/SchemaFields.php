<?php

declare(strict_types=1);

namespace App\Livewire\Shopper;

use Filament\Forms\Components\Field;
use Filament\Schemas\Schema;

/**
 * Finds the fields a Shopper form built, so an override can tighten one field
 * without copying the whole form.
 */
final class SchemaFields
{
    /**
     * @return list<Field>
     */
    public static function named(Schema $schema, string $name): array
    {
        return array_values(array_filter(
            $schema->getFlatFields(withHidden: true),
            static fn (Field $field): bool => $field->getName() === $name,
        ));
    }
}
