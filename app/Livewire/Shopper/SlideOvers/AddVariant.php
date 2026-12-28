<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use App\Livewire\Shopper\Forms\StockQuantity;
use App\Livewire\Shopper\SchemaFields;
use Filament\Schemas\Schema;
use Shopper\Livewire\SlideOvers\AddVariant as ShopperAddVariant;

/**
 * A price of 0 is refused, as on the pricing form (ManagePricing): Shopper
 * reads it as "no amount", so the variant was saved without a price.
 */
class AddVariant extends ShopperAddVariant
{
    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);

        foreach (SchemaFields::named($schema, 'quantity') as $field) {
            StockQuantity::limit($field);
        }

        foreach (SchemaFields::named($schema, 'amount') as $field) {
            $field
                ->rule('gt:0')
                ->validationMessages(['gt' => 'Harga harus lebih dari 0. Kosongkan kalau varian ini belum dijual.']);
        }

        return $schema;
    }
}
