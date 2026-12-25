<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Forms;

use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Filament\Schemas\Components\StateCasts\NumberStateCast;
use Shopper\Components\Form\MoneyInput as ShopperMoneyInput;

/**
 * Bound in place of Shopper's MoneyInput (Filament builds fields through the
 * container), so every price field of the panel uses it.
 *
 * Shopper masks the field with two decimals until something asks for its
 * currency, which an empty rupiah field never did: "149.000", the way Indonesians
 * write a hundred and forty-nine thousand, became 149.00 and was refused. Currencies
 * without minor units (IDR after patches/shopper-core-idr-zero-decimal.patch) are
 * masked and read with a dot between thousands and no decimals; others keep two.
 */
class MoneyInput extends ShopperMoneyInput
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->mutateStateForValidationUsing(fn (mixed $state): mixed => $this->readAmount($state));

        $this->dehydrateStateUsing(function (mixed $state): ?int {
            $state = $this->readAmount($state);

            if ($state === null || $state === '') {
                return null;
            }

            return is_no_division_currency($this->getCurrency())
                ? (int) $state
                : (int) round((float) $state * 100);
        });

        $this->viewData(fn (): array => self::maskFor($this->getCurrency()));
    }

    /**
     * Without Filament's number cast the form validates what staff typed:
     * the cast read "abc" as 0 and "149.000" as 149 before any rule ran.
     *
     * @return array<StateCast>
     */
    public function getDefaultStateCasts(): array
    {
        return array_values(array_filter(
            parent::getDefaultStateCasts(),
            static fn (StateCast $cast): bool => ! $cast instanceof NumberStateCast,
        ));
    }

    public function getCurrency(): string
    {
        return $this->evaluate($this->currency) ?? shopper_currency();
    }

    /**
     * @return array{thousandSeparator: string, decimalSeparator: string, precision: int}
     */
    public static function maskFor(string $currency): array
    {
        return is_no_division_currency($currency)
            ? ['thousandSeparator' => '.', 'decimalSeparator' => ',', 'precision' => 0]
            : ['thousandSeparator' => ',', 'decimalSeparator' => '.', 'precision' => 2];
    }

    /**
     * "149.000" typed past the mask is 149000 in a currency without minor units.
     */
    public static function read(mixed $state, string $currency): mixed
    {
        if (is_string($state)
            && preg_match('/^\d{1,3}(\.\d{3})+$/', trim($state)) === 1
            && is_no_division_currency($currency)) {
            return str_replace('.', '', trim($state));
        }

        return $state;
    }

    private function readAmount(mixed $state): mixed
    {
        return self::read($state, $this->getCurrency());
    }
}
