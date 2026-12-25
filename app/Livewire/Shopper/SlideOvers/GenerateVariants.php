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

        try {
            $this->validate(
                [
                    'variants.*.price' => ['nullable', 'numeric', 'min:0', CurrenciesField::amountRule($currency)],
                    'variants.*.stock' => ['nullable', 'integer', 'min:0', 'max:'.StockQuantity::MAX],
                ],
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
}
