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
 * masked and read with a dot between thousands; others keep two decimals.
 */
class MoneyInput extends ShopperMoneyInput
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->mutateStateForValidationUsing(fn (mixed $state): mixed => $this->readAmount($state));

        // "12.34" is no rupiah amount: cut to 12 it would be another one.
        $this->rule(fn (): string => self::amountRule($this->getCurrency()));
        $this->validationMessages(['regex' => fn (): string => self::ruleMessage($this->getCurrency())]);

        $this->dehydrateStateUsing(fn (mixed $state): ?int => self::toMinor($state, $this->getCurrency()));

        $this->viewData(fn (): array => self::maskFor($this->getCurrency()));

        // A pasted "150000.00" (a bank statement, a spreadsheet) has a decimal dot, which the
        // mask takes for one between thousands: 15.000.000. Pasted as a comma, it is refused.
        $this->extraAlpineAttributes(fn (): array => is_no_division_currency($this->getCurrency()) ? [
            'x-on:paste' => <<<'JS'
                const pasted = $event.clipboardData.getData('text').trim();
                if (/^\d+\.\d{1,2}$/.test(pasted)) {
                    $event.preventDefault();
                    document.execCommand('insertText', false, pasted.replace('.', ','));
                }
                JS,
        ] : []);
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
     * The mask keeps a typed comma in every currency: without decimals it dropped the
     * comma alone and "150.000,00" became 15.000.000. The rule below refuses the comma.
     *
     * @return array{thousandSeparator: string, decimalSeparator: string, precision: int}
     */
    public static function maskFor(string $currency): array
    {
        return is_no_division_currency($currency)
            ? ['thousandSeparator' => '.', 'decimalSeparator' => ',', 'precision' => 2]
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

    /** What an amount in the currency looks like once read. */
    public static function amountRule(string $currency): string
    {
        return is_no_division_currency($currency) ? 'regex:/^\d+$/' : 'regex:/^\d+(\.\d{0,2})?$/';
    }

    public static function ruleMessage(string $currency): string
    {
        return is_no_division_currency($currency)
            ? 'Tulis nominal dalam angka bulat, misalnya 25.000.'
            : 'Tulis nominal dengan paling banyak dua desimal, misalnya 25.50.';
    }

    /** The typed amount in the unit amounts are stored in. */
    public static function toMinor(mixed $state, string $currency): ?int
    {
        $state = self::read($state, $currency);

        if ($state === null || $state === '') {
            return null;
        }

        return is_no_division_currency($currency) ? (int) $state : (int) round((float) $state * 100);
    }

    /** A stored amount as staff type it. */
    public static function fromMinor(int $amount, string $currency): string
    {
        return is_no_division_currency($currency) ? (string) $amount : number_format($amount / 100, 2, '.', '');
    }

    private function readAmount(mixed $state): mixed
    {
        return self::read($state, $this->getCurrency());
    }
}
