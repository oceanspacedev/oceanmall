<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use App\Livewire\Shopper\Forms\MoneyInput;
use App\Livewire\Shopper\SchemaFields;
use App\Models\User;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Shopper\Components\Form\CurrenciesField;
use Shopper\Core\Enum\DiscountRequirement;
use Shopper\Core\Enum\DiscountType;
use Shopper\Core\Models\Contracts\Product;
use Shopper\Core\Models\Zone;
use Shopper\Livewire\SlideOvers\DiscountForm as ShopperDiscountForm;

/**
 * Shopper refuses any start date before now, also for a discount that is
 * already running, so staff could neither edit nor switch off a live coupon.
 * A saved discount keeps its own start date; a new one still starts now or later.
 *
 * Its amounts are plain number fields: "25.000", the way Indonesians write
 * twenty-five thousand, was saved as Rp 25 without a word.
 */
class DiscountForm extends ShopperDiscountForm
{
    private const array NUMBERS = ['value', 'min_required_value', 'usage_limit'];

    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);

        foreach (SchemaFields::named($schema, 'start_at') as $field) {
            if ($field instanceof DateTimePicker) {
                $field->minDate(fn (): string => $this->earliestStart());
            }
        }

        foreach (SchemaFields::named($schema, 'code') as $field) {
            foreach ($field->getHintActions() as $generate) {
                $generate->color('primary');
            }
        }

        foreach (SchemaFields::named($schema, 'products') as $field) {
            if ($field instanceof Select) {
                $field->getSearchResultsUsing(static fn (string $search): array => self::matching(
                    resolve(Product::class)::query()->scopes('publish'), ['name'], $search,
                )->pluck('name', 'id')->all());
            }
        }

        foreach (SchemaFields::named($schema, 'customers') as $field) {
            if ($field instanceof Select) {
                $field->getSearchResultsUsing(static fn (string $search): array => self::matching(
                    User::query()->scopes('customers'), ['first_name', 'last_name', 'email'], $search,
                )->get()->pluck('full_name', 'id')->all());
            }
        }

        foreach (SchemaFields::named($schema, 'value') as $field) {
            // Shopper names it after the coupon's type; before one is picked it read "Value".
            $field->label(static fn (Get $get): string => match ($get('type')) {
                DiscountType::Percentage->value => __('shopper::pages/discounts.percentage'),
                DiscountType::FixedAmount->value => __('shopper::pages/discounts.fixed_amount'),
                default => 'Nilai potongan',
            });
        }

        foreach (self::NUMBERS as $name) {
            foreach (SchemaFields::named($schema, $name) as $field) {
                if ($field instanceof TextInput) {
                    // A browser's number field may rewrite or drop what was typed.
                    $field->type('text');
                }
            }
        }

        return $schema;
    }

    public function store(): void
    {
        $this->readNumbers();

        parent::store();
    }

    /**
     * Read and checked as typed: Filament casts a number field before its rules
     * run, so "25.000" and "25,5" would both reach them as 25.
     */
    private function readNumbers(): void
    {
        $currency = $this->amountCurrency();

        foreach (self::NUMBERS as $name) {
            $this->data[$name] = MoneyInput::read($this->data[$name] ?? null, $currency);
        }

        $amount = ['nullable', CurrenciesField::amountRule($currency)];
        $whole = ['nullable', 'integer', 'max:2147483647'];
        $requirement = $this->data['min_required'] ?? null;

        $rules = [
            'data.value' => ($this->data['type'] ?? null) === DiscountType::FixedAmount->value ? $amount : $whole,
            'data.usage_limit' => $whole,
        ];

        if (filled($requirement) && $requirement !== DiscountRequirement::None->value) {
            $rules['data.min_required_value'] = $requirement === DiscountRequirement::Price->value ? $amount : $whole;
        }

        $this->validate(
            $rules,
            ['regex' => MoneyInput::ruleMessage($currency)],
            [
                'data.value' => __('shopper::pages/discounts.percentage'),
                'data.min_required_value' => __('shopper::pages/discounts.min_value'),
                'data.usage_limit' => __('shopper::pages/discounts.usage_value'),
            ],
        );
    }

    /**
     * Ten rows with $search in one of the columns, whatever its case: LIKE
     * alone tells "cincin" from "Cincin" on PostgreSQL.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $columns
     * @return Builder<TModel>
     */
    private static function matching(Builder $query, array $columns, string $search): Builder
    {
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($search))).'%';

        return $query
            ->where(static function (Builder $any) use ($columns, $pattern): void {
                foreach ($columns as $column) {
                    $any->orWhereRaw("lower({$column}) like ? escape '!'", [$pattern]);
                }
            })
            ->limit(10);
    }

    private function amountCurrency(): string
    {
        $zone = filled($this->data['zone_id'] ?? null) ? Zone::query()->find($this->data['zone_id']) : null;

        return $zone->currency_code ?? shopper_currency();
    }

    /** Today counts from midnight: that is the time the picker fills in when staff pick today. */
    private function earliestStart(): string
    {
        $today = today();
        $saved = $this->discount->exists ? $this->discount->start_at : null;

        return ($saved !== null && $saved->lessThan($today) ? $saved : $today)->format('Y-m-d H:i:s');
    }
}
