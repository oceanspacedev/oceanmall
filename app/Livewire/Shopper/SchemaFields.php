<?php

declare(strict_types=1);

namespace App\Livewire\Shopper;

use Filament\Forms\Components\Field;
use Filament\Schemas\Schema;

/**
 * Finds the fields a Shopper form built, so an override's form() can tighten one
 * field without copying the whole form.
 */
final class SchemaFields
{
    /**
     * @return list<Field>
     */
    public static function named(Schema $schema, string $name): array
    {
        // Listing the fields fixes their keys, and Filament names the schema after
        // its method only once form() returned. Without the name here every field
        // would be "data.x" for the browser and "form.x" for the server: a select
        // then finds no option and an upload no file.
        $schema->key('form');

        return array_values(array_filter(
            $schema->getFlatFields(withHidden: true),
            static fn (Field $field): bool => $field->getName() === $name,
        ));
    }
}
