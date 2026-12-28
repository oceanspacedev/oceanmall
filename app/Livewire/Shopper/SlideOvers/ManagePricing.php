<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use App\Livewire\Shopper\SchemaFields;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Shopper\Livewire\SlideOvers\ManagePricing as ShopperManagePricing;

/**
 * Shopper's pricing form said "Harga produk Anda telah diperbarui!" for a price
 * of 0 or an emptied field while it kept the old price (its save skips an
 * amount that is not truthy). Shopper treats 0 as "no amount" everywhere and a
 * free product is no rule of this store, and the price list has its own delete
 * action, so a 0 is refused, and so is an empty field for a currency that has a
 * price. A currency without a price may stay empty: the product is not sold in it.
 */
class ManagePricing extends ShopperManagePricing
{
    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);

        foreach (SchemaFields::named($schema, 'amount') as $field) {
            $currencyId = (int) Str::before((string) $field->getStatePath(isAbsolute: false), '.');

            $field
                ->required(fn (Get $get): bool => $get($currencyId.'.compare_amount') !== null || $this->hasPriceIn($currencyId))
                ->rule('gt:0')
                ->validationMessages([
                    'required' => 'Isi harganya. Untuk berhenti menjual di mata uang ini, hapus harganya dari daftar harga.',
                    'gt' => 'Harga harus lebih dari 0. Untuk berhenti menjual di mata uang ini, hapus harganya dari daftar harga.',
                ]);
        }

        return $schema;
    }

    public function save(): void
    {
        // Field errors first: a 0, text or an emptied saved price is named in its field.
        $this->validate();

        if (collect($this->data ?? [])->every(static fn (mixed $price): bool => blank(data_get($price, 'amount')))) {
            $this->addError('data.'.$this->currencies->first()?->id.'.amount', 'Isi harga untuk minimal satu mata uang.');

            return;
        }

        parent::save();
    }

    private function hasPriceIn(int $currencyId): bool
    {
        return $this->model->prices->contains('currency_id', $currencyId); // @phpstan-ignore property.notFound
    }
}
