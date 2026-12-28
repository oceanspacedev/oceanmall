<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use App\Livewire\Shopper\Forms\StockQuantity;
use App\Livewire\Shopper\SchemaFields;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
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

        foreach (['quantity', 'security_stock'] as $name) {
            foreach (SchemaFields::named($schema, $name) as $field) {
                StockQuantity::limit($field);
            }
        }

        return $schema;
    }

    /**
     * Shopper creates the product, then its stock, categories and media, each
     * on its own: a failure on the way left a published product without stock.
     */
    public function store(): void
    {
        DB::transaction(fn () => parent::store());
    }
}
