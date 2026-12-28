<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use App\Livewire\Shopper\Collections\CollectionProducts;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Schema;
use Shopper\Livewire\Pages\Collection\Edit;

/** Shopper names its product table by class, so the panel's own table has to be put in its place here. */
class CollectionEdit extends Edit
{
    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);
        // The same key as in SchemaFields::named(): listing the components fixes it.
        $schema->key('form');

        foreach ($schema->getFlatComponents(withHidden: true) as $component) {
            if ($component instanceof Livewire) {
                $component->component(CollectionProducts::class);
            }
        }

        return $schema;
    }
}
