<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use App\Livewire\Shopper\Forms\MoneyInput;
use App\Livewire\Shopper\SchemaFields;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Shopper\Components\Form\CurrenciesField;
use Shopper\Core\Enum\Rule;
use Shopper\Livewire\SlideOvers\CollectionRules as ShopperCollectionRules;

/**
 * The value of a condition is a plain number field: "price below 200.000", the way
 * Indonesians write two hundred thousand, was saved as Rp 200 without a word and the
 * collection came out empty.
 */
class CollectionRules extends ShopperCollectionRules
{
    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);

        foreach (SchemaFields::named($schema, 'rules') as $conditions) {
            $conditions->columns(['default' => 1, 'sm' => 4]);

            foreach ((array) $conditions->getDefaultChildComponents() as $field) {
                if (! $field instanceof Field) {
                    continue;
                }

                if ($field->getName() === 'rule') {
                    // "Tanggal produk dibuat" was cut off in a third of the row.
                    $field->columnSpan(['sm' => 2]);
                }

                if (in_array($field->getName(), ['value', 'date_value', 'boolean_value'], true)) {
                    // Without a value Shopper refuses the save under a key no field has: nothing happened.
                    $field->required();
                }

                if ($field instanceof TextInput) {
                    // A browser's number field drops "1.500.000".
                    $field->type('text');
                }
            }

            // Looking for the field made a copy of its own for every condition already on the page.
            $conditions->clearCachedDefaultChildSchemas();
        }

        return $schema;
    }

    public function store(): void
    {
        $this->readNumbers();

        parent::store();
    }

    /** Read and checked as typed: Filament casts a number field before its rules run. */
    private function readNumbers(): void
    {
        $currency = shopper_currency();
        $rules = [];
        $names = [];

        foreach ($this->data['rules'] ?? [] as $key => $condition) {
            $rule = $condition['rule'] ?? null;
            $rule = $rule instanceof Rule ? $rule : Rule::tryFrom((string) $rule);

            if ($rule === null || ! $rule->isNumeric() || $rule === Rule::ProductRating) {
                continue;
            }

            $this->data['rules'][$key]['value'] = MoneyInput::read($condition['value'] ?? null, $currency);
            $names["data.rules.{$key}.value"] = __('shopper::forms.label.value');
            $rules["data.rules.{$key}.value"] = $rule->isPrice()
                ? ['nullable', CurrenciesField::amountRule($currency)]
                : ['nullable', 'integer', 'min:0', 'max:2147483647'];
        }

        if ($rules !== []) {
            $this->validate($rules, ['regex' => MoneyInput::ruleMessage($currency)], $names);
        }
    }
}
