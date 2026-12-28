<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use App\Livewire\Shopper\Forms\MoneyInput;
use App\Livewire\Shopper\Forms\StockQuantity;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Shopper\Actions\Store\InitialQuantityInventory;
use Shopper\Components\Form\CurrenciesField;
use Shopper\Core\Macros\Arr;
use Shopper\Core\Models\AttributeValue;
use Shopper\Core\Models\ProductVariant;
use Shopper\Livewire\SlideOvers\GenerateVariants as ShopperGenerateVariants;

/**
 * One row for each combination of the product's options and for each variant the product already has.
 *
 * Saving writes only what staff changed. Shopper wrote every row back: the stock of all warehouses went to the
 * default one with its history deleted, cost and compare prices were lost, and a variant no row held was deleted
 * with its stock, which on a product with one attribute was every variant. Here a variant goes only when staff
 * remove its row, and the stock of a variant that exists is changed on its own page, per warehouse.
 *
 * The form shows no field errors, so a refusal is also a toast naming the variant.
 */
class GenerateVariants extends ShopperGenerateVariants
{
    /**
     * The product's variants as the form showed them.
     *
     * @var array<int, array{name: string, sku: string|null, amount: int|null}>
     */
    #[Locked]
    public array $listed = [];

    /**
     * The option values each row stands for, by the row's key.
     *
     * @var array<string, list<int>>
     */
    #[Locked]
    public array $options = [];

    /** state() as the form showed it. */
    #[Locked]
    public string $opened = '';

    public function mapVariantPermutations(): void
    {
        $currencyId = (int) shopper_setting('default_currency_id');
        $this->opened = $this->state();
        $this->options = [];
        $variants = $this->product->variants()->with(['values.attribute', 'prices'])->orderBy('position')->orderBy('id')->get();

        $this->listed = $variants->mapWithKeys(static fn (ProductVariant $variant): array => [$variant->id => [
            'name' => (string) $variant->name,
            'sku' => $variant->sku,
            'amount' => $variant->prices->firstWhere('currency_id', $currencyId)?->amount,
        ]])->all();

        $options = collect($this->availableOptions)
            ->filter(static fn (array $attribute): bool => $attribute['values'] !== [])
            ->mapWithKeys(static fn (array $attribute): array => [$attribute['name'] => array_values($attribute['values'])])
            ->all();

        $this->variants = $this->mapVariantsToProductOptions($options, $variants->map(static fn (ProductVariant $variant): array => [
            'id' => $variant->id,
            'stock' => $variant->stock,
            'values' => $variant->values
                ->mapWithKeys(static fn (AttributeValue $value): array => [$value->attribute->name => ['id' => $value->id, 'value' => $value->value]])
                ->all(),
        ])->all());
    }

    public function generate(): void
    {
        $this->authorize('edit_product_variants');

        $currency = shopper_currency();
        $this->variants = array_map(static fn (array $row): array => [
            ...$row,
            'price' => MoneyInput::read($row['price'] ?? null, $currency),
        ], $this->variants);
        $this->refuseWhatCannotBeSaved($currency);

        [$existing, $new] = collect($this->variants)->partition(static fn (array $row): bool => filled($row['variant_id'] ?? null));
        $removed = array_values(array_diff(array_keys($this->listed), $existing->pluck('variant_id')->map(intval(...))->all()));

        if ($removed !== []) {
            $this->authorize('delete_product_variants');
        }

        if ($new->isNotEmpty()) {
            $this->authorize('add_product_variants');
        }

        $saved = DB::transaction(function () use ($existing, $new, $removed, $currency): bool {
            $this->product->newQuery()->whereKey($this->product->getKey())->lockForUpdate()->first();

            if ($this->state() !== $this->opened) {
                return false;
            }

            $this->product->variants()->whereKey($removed)->get()->each->delete();

            // Two variants may trade their codes: the changed ones are free before any is given out.
            $recoded = $existing->filter(fn (array $row): bool => ($row['sku'] ?? null) !== ($this->listed[$row['variant_id']]['sku'] ?? null));
            $this->product->variants()->whereKey($recoded->pluck('variant_id')->all())->update(['sku' => null]);

            $existing->each(function (array $row) use ($currency): void {
                $this->change($this->product->variants()->findOrFail($row['variant_id']), $row, $currency);
            });
            $new->each(function (array $row) use ($currency): void {
                $this->add($row, $currency);
            });

            return true;
        });

        if (! $saved) {
            Notification::make()
                ->title('Varian produk ini berubah sejak panel dibuka.')
                ->body('Belum ada yang disimpan. Tutup panel ini, lalu buka lagi.')
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('shopper::pages/products.notifications.variation_generate'))
            ->success()
            ->send();

        $this->redirect(route('shopper.products.edit', ['product' => $this->product, 'tab' => 'variants']), navigate: true);
    }

    public function render(): View
    {
        return view('livewire.shopper.products.generate-variants');
    }

    /** What a save builds on: the currency prices are typed in, and which variants there are with which options. */
    private function state(): string
    {
        $variants = $this->product->variants()->with('values')->get()
            ->mapWithKeys(static fn (ProductVariant $variant): array => [$variant->id => $variant->values->pluck('id')->sort()->values()->all()])
            ->sortKeys();

        return json_encode([(int) shopper_setting('default_currency_id'), $variants], JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, list<array{id: int, value: string}>>  $options
     * @param  array<array-key, array{id: int, stock: int, values: array<string, array{id: int, value: string}>}>  $variants
     * @return list<array<string, mixed>>
     */
    protected function mapVariantsToProductOptions(array $options, array $variants): array
    {
        $combinations = array_values(Arr::permutate($options));
        $held = [];

        // A variant of exactly this combination first (one without options goes by its name), then one made before
        // an attribute was added.
        foreach ([true, false] as $exact) {
            foreach ($combinations as $row => $combination) {
                if (isset($held[$row])) {
                    continue;
                }

                $index = array_find_key($variants, fn (array $variant): bool => $variant['values'] === []
                    ? $exact && $this->isNamedAfter($variant['id'], $combination)
                    : self::sells($variant['values'], $combination, $exact));

                if ($index !== null) {
                    $held[$row] = ['exact' => $exact, ...$variants[$index]];
                    unset($variants[$index]);
                }
            }
        }

        $rows = [];

        foreach ($combinations as $row => $combination) {
            $variant = $held[$row] ?? null;
            $name = Arr::performPermutationIntoWord($combination, 'value');

            $rows[] = $variant === null
                ? $this->row(null, $name, $this->skuOf($combination), 0, Arr::getPermutationIds($combination))
                : $this->row($variant['id'], $variant['exact'] ? null : $name, null, $variant['stock'], Arr::getPermutationIds($combination));
        }

        // What no combination of today's options sells stays a row of its own, for staff to keep or remove.
        foreach ($variants as $variant) {
            $rows[] = [
                ...$this->row($variant['id'], null, null, $variant['stock'], array_column($variant['values'], 'id')),
                'fits' => $combinations === [],
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, array{id: int, value: string}>  $values  the variant's value of each attribute
     * @param  array<string, array{id: int, value: string}>  $combination
     */
    private static function sells(array $values, array $combination, bool $exact): bool
    {
        if ($exact && count($values) !== count($combination)) {
            return false;
        }

        return array_all(
            $values,
            static fn (array $value, string $attribute): bool => ($combination[$attribute]['id'] ?? null) === $value['id'],
        );
    }

    /** @param  array<string, array{id: int, value: string}>  $combination */
    private function isNamedAfter(int $variantId, array $combination): bool
    {
        return mb_strtolower(trim($this->listed[$variantId]['name'])) === mb_strtolower(Arr::performPermutationIntoWord($combination, 'value'));
    }

    /**
     * @param  list<int>  $values
     * @return array<string, mixed>
     */
    private function row(?int $variantId, ?string $name, ?string $sku, int $stock, array $values): array
    {
        $key = Str::random();
        $this->options[$key] = $values;
        $listed = $this->listed[$variantId] ?? null;
        $amount = $listed['amount'] ?? null;

        return [
            'key' => $key,
            'variant_id' => $variantId,
            'name' => $name ?? $listed['name'] ?? '',
            'sku' => $sku ?? $listed['sku'] ?? null,
            'price' => $amount === null ? null : MoneyInput::fromMinor($amount, shopper_currency()),
            'stock' => $stock,
            'fits' => true,
        ];
    }

    /** @param  array<string, array{id: int, value: string}>  $combination */
    private function skuOf(array $combination): string
    {
        $slug = mb_strtoupper(Str::slug(Arr::performPermutationIntoWord($combination, 'value', '-')));

        return $this->product->sku ? "{$this->product->sku}-{$slug}" : $slug;
    }

    /** @param  array<string, mixed>  $row */
    private function change(ProductVariant $variant, array $row, string $currency): void
    {
        $listed = $this->listed[$variant->id] ?? null;
        $typed = ['name' => (string) $row['name'], 'sku' => filled($row['sku'] ?? null) ? (string) $row['sku'] : null];
        $variant->update(array_filter(
            $typed,
            static fn (?string $value, string $field): bool => $listed === null || $value !== $listed[$field],
            ARRAY_FILTER_USE_BOTH,
        ));

        $amount = MoneyInput::toMinor($row['price'] ?? null, $currency);
        if ($amount !== null && $amount !== ($listed['amount'] ?? null)) {
            $this->savePrice($variant, $amount);
        }

        if (isset($this->options[$row['key']])) {
            $variant->values()->sync($this->options[$row['key']]);
        }
    }

    /** @param  array<string, mixed>  $row */
    private function add(array $row, string $currency): void
    {
        /** @var ProductVariant $variant */
        $variant = $this->product->variants()->create([
            'name' => $row['name'],
            'sku' => $row['sku'] ?? null,
            'position' => (int) $this->product->variants()->max('position') + 1,
        ]);

        if ((int) MoneyInput::toMinor($row['price'] ?? null, $currency) > 0) {
            $this->savePrice($variant, (int) MoneyInput::toMinor($row['price'], $currency));
        }

        if ((int) ($row['stock'] ?? 0) > 0) {
            app()->call(InitialQuantityInventory::class, ['quantity' => (int) $row['stock'], 'product' => $variant]);
        }

        $variant->values()->sync($this->options[$row['key']] ?? []);
    }

    /** Only the amount: the cost and compare price beside it, and prices in another currency, stay. */
    private function savePrice(ProductVariant $variant, int $amount): void
    {
        $variant->prices()->updateOrCreate(['currency_id' => (int) shopper_setting('default_currency_id')], ['amount' => $amount]);
    }

    private function refuseWhatCannotBeSaved(string $currency): void
    {
        $rules = [
            'variants.*.name' => ['required', 'string', 'max:255'],
            'variants.*.sku' => [
                'nullable',
                'string',
                'max:255',
                'distinct:ignore_case',
                // The listed ones are either rows here, so distinct already, or deleted by this save.
                Rule::unique(shopper_table('product_variants'), 'sku')
                    ->where('product_id', $this->product->id)
                    ->whereNotIn('id', array_keys($this->listed)),
            ],
        ];

        foreach ($this->variants as $index => $row) {
            $priced = ($this->listed[(int) ($row['variant_id'] ?? 0)]['amount'] ?? 0) > 0;
            $rules["variants.{$index}.price"] = [$priced ? 'required' : 'nullable', 'numeric', $priced ? 'gt:0' : 'min:0', CurrenciesField::amountRule($currency)];

            if (blank($row['variant_id'] ?? null)) {
                $rules["variants.{$index}.stock"] = ['nullable', 'integer', 'min:0', 'max:'.StockQuantity::MAX];
            }
        }

        try {
            $this->validate($rules, attributes: [
                'variants.*.name' => __('shopper::forms.label.name'),
                'variants.*.sku' => __('shopper::forms.label.sku'),
                'variants.*.price' => __('shopper::forms.label.price'),
                'variants.*.stock' => __('shopper::words.stock'),
            ]);
        } catch (ValidationException $e) {
            $key = (string) array_key_first($e->errors());
            $row = $this->variants[explode('.', $key)[1] ?? ''] ?? [];

            Notification::make()
                ->title(($row['name'] ?? '').': '.$e->validator->errors()->first($key))
                ->danger()
                ->send();

            throw $e;
        }
    }
}
