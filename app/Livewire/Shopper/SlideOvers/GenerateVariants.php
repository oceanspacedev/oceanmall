<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use App\Livewire\Shopper\Forms\MoneyInput;
use App\Livewire\Shopper\Forms\StockQuantity;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;
use Shopper\Components\Form\CurrenciesField;
use Shopper\Livewire\SlideOvers\GenerateVariants as ShopperGenerateVariants;

/**
 * Shopper saves the generated variants' price and stock as typed: a stock above
 * the integer column failed with a 500 and "149.000" became Rp 149. Its form
 * shows no field errors, so a refusal is also a toast naming the variant.
 */
class GenerateVariants extends ShopperGenerateVariants
{
    public function generate(): void
    {
        $currency = shopper_currency();

        $this->variants = array_map(static function (array $variant) use ($currency): array {
            $variant['price'] = MoneyInput::read($variant['price'] ?? null, $currency);

            return $variant;
        }, $this->variants);

        $rules = ['variants.*.price' => ['nullable', 'numeric', 'min:0', CurrenciesField::amountRule($currency)]];

        foreach ($this->variants as $index => $variant) {
            $rules["variants.{$index}.stock"] = [
                'nullable',
                'integer',
                'min:'.$this->lowestStock($variant),
                'max:'.StockQuantity::MAX,
            ];
        }

        try {
            $this->validate(
                $rules,
                attributes: [
                    'variants.*.price' => __('shopper::forms.label.price'),
                    'variants.*.stock' => __('shopper::words.stock'),
                ],
            );
        } catch (ValidationException $e) {
            $key = (string) array_key_first($e->errors());
            $variant = $this->variants[(int) explode('.', $key)[1]] ?? [];

            Notification::make()
                ->title(($variant['name'] ?? '').': '.$e->validator->errors()->first($key))
                ->danger()
                ->send();

            throw $e;
        }

        parent::generate();
    }

    /**
     * An oversold variant is listed with the stock it owes. Shopper writes a stock
     * above 0 only, so that row keeps its stock and must not stop the others.
     *
     * @param  array<string, mixed>  $variant
     */
    private function lowestStock(array $variant): int
    {
        if (blank($variant['variant_id'] ?? null) || (int) ($variant['stock'] ?? 0) >= 0) {
            return 0;
        }

        return min(0, (int) $this->product->variants()->find($variant['variant_id'])?->stock);
    }
}
