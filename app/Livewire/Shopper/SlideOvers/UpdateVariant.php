<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use App\Livewire\Shopper\Forms\PackageDimensions;
use Filament\Schemas\Schema;
use Shopper\Livewire\SlideOvers\UpdateVariant as ShopperUpdateVariant;

class UpdateVariant extends ShopperUpdateVariant
{
    public function form(Schema $schema): Schema
    {
        return PackageDimensions::limit(parent::form($schema));
    }

    public function save(): void
    {
        $this->data = PackageDimensions::readWeight($this->data);

        parent::save();
    }
}
