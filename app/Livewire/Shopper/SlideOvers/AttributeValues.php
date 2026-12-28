<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use Filament\Tables\Table;

/** On a phone the value's name gets the room of its key, which only the address of a filter uses. */
class AttributeValues extends \Shopper\Livewire\SlideOvers\AttributeValues
{
    public function table(Table $table): Table
    {
        $configured = parent::table($table);
        $configured->getColumn('key')?->visibleFrom('md');

        return $configured;
    }
}
