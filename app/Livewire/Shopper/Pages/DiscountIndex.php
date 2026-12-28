<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Shopper\Core\Enum\DiscountApplyTo;
use Shopper\Core\Enum\DiscountEligibility;
use Shopper\Core\Enum\DiscountType;
use Shopper\Livewire\Pages\Discount\Index;

/**
 * Shopper prints the stored codes ("percentage", "fixed_amount", "order",
 * "everyone") in the discount list; staff read the enum labels instead.
 */
class DiscountIndex extends Index
{
    public function table(Table $table): Table
    {
        $configured = parent::table($table);

        $labels = [
            'type' => DiscountType::class,
            'apply_to' => DiscountApplyTo::class,
            'eligibility' => DiscountEligibility::class,
        ];

        foreach ($labels as $name => $enum) {
            $column = $configured->getColumn($name);

            if ($column instanceof TextColumn) {
                $column->formatStateUsing(static function (mixed $state) use ($enum): mixed {
                    $case = $state instanceof $enum ? $state : $enum::tryFrom((string) $state);

                    return $case?->getLabel() ?? $state;
                });
            }
        }

        // On a phone the amount stands next to the code: "10%" or "Rp 15.000" says which type it is.
        $configured->getColumn('type')?->visibleFrom('md');

        return $configured;
    }
}
