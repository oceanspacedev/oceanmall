<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use App\Livewire\Shopper\SchemaFields;
use Filament\Schemas\Schema;
use Shopper\Livewire\SlideOvers\AddProduct as ShopperAddProduct;

class AddProduct extends ShopperAddProduct
{
    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);

        // Shopper leaves the product type picker on Filament's default label ("Type").
        foreach (SchemaFields::named($schema, 'type') as $field) {
            $field->label(__('shopper::forms.label.type'));
        }

        return $schema;
    }
}
