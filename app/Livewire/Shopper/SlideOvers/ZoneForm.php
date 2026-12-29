<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use App\Actions\GetCountriesByZone;
use App\Livewire\Shopper\SchemaFields;
use Filament\Schemas\Schema;
use Shopper\Core\Models\Carrier;
use Shopper\Core\Models\PaymentMethod;

/** Says what to make first when a zone cannot be saved yet: its payment methods and couriers are required. */
class ZoneForm extends \Shopper\Livewire\SlideOvers\ZoneForm
{
    /** Shopper syncs the zone's countries after it saved the zone, so after the flush of that save. */
    public function store(): void
    {
        parent::store();

        GetCountriesByZone::flush();
    }

    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);

        foreach (SchemaFields::named($schema, 'payments') as $field) {
            $field->helperText(PaymentMethod::query()->exists() ? null : 'Belum ada metode pembayaran. Tambahkan dulu di Pengaturan, menu Metode pembayaran.');
        }

        foreach (SchemaFields::named($schema, 'carriers') as $field) {
            $field->helperText(Carrier::query()->exists() ? null : 'Belum ada kurir. Tambahkan dulu di Pengaturan, menu Kurir.');
        }

        return $schema;
    }
}
