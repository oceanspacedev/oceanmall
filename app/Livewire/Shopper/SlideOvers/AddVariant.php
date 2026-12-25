<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use App\Livewire\Shopper\Forms\StockQuantity;
use App\Livewire\Shopper\SchemaFields;
use Filament\Schemas\Schema;
use Shopper\Livewire\SlideOvers\AddVariant as ShopperAddVariant;

class AddVariant extends ShopperAddVariant
{
    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);

        foreach (SchemaFields::named($schema, 'quantity') as $field) {
            StockQuantity::limit($field);
        }

        return $schema;
    }
}
