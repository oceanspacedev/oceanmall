<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Products;

use App\Livewire\Shopper\Forms\PackageDimensions;
use Filament\Schemas\Schema;
use Shopper\Livewire\Components\Products\Form\Shipping as ShopperShipping;

class Shipping extends ShopperShipping
{
    public function form(Schema $schema): Schema
    {
        return PackageDimensions::limit(parent::form($schema));
    }

    public function store(): void
    {
        $this->data = PackageDimensions::readWeight($this->data);

        parent::store();
    }
}
