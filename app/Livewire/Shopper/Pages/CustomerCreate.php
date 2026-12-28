<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use App\Livewire\Shopper\SchemaFields;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Shopper\Livewire\Pages\Customers\Create;

/**
 * Shopper's button that makes a password filled the first field only: the form then asked staff to
 * type a password they never saw into the second.
 */
class CustomerCreate extends Create
{
    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);

        foreach (SchemaFields::named($schema, 'password') as $field) {
            // Shopper's one action on this field.
            foreach ($field->getHintActions() as $generate) {
                $generate->color('primary')->action(static function (Set $set): void {
                    $password = Str::password(12);

                    $set('password', $password);
                    $set('password_confirmation', $password);
                });
            }
        }

        return $schema;
    }
}
