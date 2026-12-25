<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use App\Livewire\Shopper\SchemaFields;
use Filament\Forms\Components\DateTimePicker;
use Filament\Schemas\Schema;
use Shopper\Livewire\SlideOvers\DiscountForm as ShopperDiscountForm;

/**
 * Shopper refuses any start date before now, also for a discount that is
 * already running, so staff could neither edit nor switch off a live coupon.
 * A saved discount keeps its own start date; a new one still starts now or later.
 */
class DiscountForm extends ShopperDiscountForm
{
    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);

        foreach (SchemaFields::named($schema, 'start_at') as $field) {
            if ($field instanceof DateTimePicker) {
                $field->minDate(fn (): string => $this->earliestStart());
            }
        }

        return $schema;
    }

    private function earliestStart(): string
    {
        $now = now();
        $saved = $this->discount->exists ? $this->discount->start_at : null;

        return ($saved !== null && $saved->lessThan($now) ? $saved : $now)->format('Y-m-d H:i:s');
    }
}
