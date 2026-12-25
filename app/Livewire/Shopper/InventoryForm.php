<?php

declare(strict_types=1);

namespace App\Livewire\Shopper;

use App\Observers\InventoryObserver;
use App\Shipping\Contracts\ResolvesDestinations;
use App\Shipping\Contracts\ValidatesOriginIds;
use App\Shipping\InventoryOrigins;
use App\Shipping\PinPointInput;
use App\Shipping\ShippingCapabilities;
use App\Shipping\WarehousePinPoints;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Shopper\Components\Section;
use Shopper\Components\Separator;
use Shopper\Livewire\Components\Settings\Locations\InventoryForm as ShopperInventoryForm;
use Shopper\Shipping\Contracts\ShippingDriver;

/**
 * Shopper location form plus the warehouse shipping origin: the coordinates
 * Shopper stores but does not expose (always), and one origin ID per
 * configured shipping driver that needs one (ShippingCapabilities::originDrivers():
 * ResolvesDestinations, RequiresOriginId or ValidatesOriginIds). Origins live in inventory_shipping_origins; the
 * form state `shipping_origins.{driver}` is saved by InventoryObserver.
 */
final class InventoryForm extends ShopperInventoryForm
{
    /** Origin id rules for drivers that do not implement ValidatesOriginIds. */
    public const DEFAULT_ORIGIN_RULES = ['nullable', 'string', 'max:100'];

    public function mount(): void
    {
        $this->form->fill([
            ...$this->inventory->toArray(),
            InventoryObserver::ATTRIBUTE => $this->inventory->exists
                ? resolve(InventoryOrigins::class)->allFor($this->inventory)
                : [],
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);

        $originFields = resolve(ShippingCapabilities::class)
            ->originDrivers()
            ->map(static fn (ShippingDriver $driver, string $code): TextInput => TextInput::make(InventoryObserver::ATTRIBUTE.'.'.$code)
                ->label(__('shopper::pages/settings/global.location.shipping_origin_id', ['provider' => $driver->name()]))
                ->helperText(__('shopper::pages/settings/global.location.shipping_origin_helper', ['provider' => $driver->name()]))
                // The driver knows its id format (numeric RajaOngkir ids,
                // string area ids...); any string otherwise.
                ->rules($driver instanceof ValidatesOriginIds
                    ? $driver->originIdRules()
                    : self::DEFAULT_ORIGIN_RULES))
            ->values()
            ->all();

        // The selling provider quotes and collects by these coordinates:
        // without them checkout offers no courier from this warehouse.
        $pinRequired = resolve(WarehousePinPoints::class)->required();

        return $schema->components([
            ...$schema->getComponents(),
            Separator::make(),
            Section::make(__('shopper::pages/settings/global.location.shipping_origin'))
                ->aside()
                ->compact()
                ->description(__('shopper::pages/settings/global.location.shipping_origin_summary'))
                ->extraAttributes(['class' => 'sh-section-aside'])
                ->schema([
                    ...$originFields,
                    // Text, not number fields: see PinPointInput.
                    TextInput::make('latitude')
                        ->label(__('shopper::forms.label.latitude'))
                        ->helperText(__('shopper::pages/settings/global.location.'.($pinRequired ? 'latitude_required_helper' : 'latitude_helper')))
                        ->inputMode('decimal')
                        ->live(onBlur: true)
                        ->afterStateUpdated(fn () => $this->readPinPoint())
                        ->requiredWith('longitude')
                        ->rules(['nullable', 'numeric', 'between:-90,90'])
                        ->validationMessages($this->pinPointMessages('latitude')),
                    TextInput::make('longitude')
                        ->label(__('shopper::forms.label.longitude'))
                        ->helperText(__('shopper::pages/settings/global.location.'.($pinRequired ? 'longitude_required_helper' : 'longitude_helper')))
                        ->inputMode('decimal')
                        ->live(onBlur: true)
                        ->afterStateUpdated(fn () => $this->readPinPoint())
                        ->requiredWith('latitude')
                        ->rules(['nullable', 'numeric', 'between:-180,180'])
                        ->validationMessages($this->pinPointMessages('longitude')),
                ]),
        ]);
    }

    public function store(): void
    {
        // Also here, not only on blur: Enter in a field saves without leaving it.
        $this->readPinPoint();

        parent::store();
    }

    /**
     * Shopper's form with one change: its save button also carried
     * wire:click="store", so every save ran twice and a form the browser
     * refused to submit was saved all the same.
     */
    public function render(): View
    {
        return view('livewire.shopper.inventory-form');
    }

    /** Puts what was typed or pasted into the two fields as decimal degrees. */
    private function readPinPoint(): void
    {
        $this->data = [
            ...($this->data ?? []),
            ...PinPointInput::read($this->data['latitude'] ?? null, $this->data['longitude'] ?? null),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function pinPointMessages(string $field): array
    {
        $invalid = __('shopper::pages/settings/global.location.'.$field.'_invalid');

        return [
            'numeric' => $invalid,
            'between' => $invalid,
            'required_with' => __('shopper::pages/settings/global.location.pin_point_incomplete'),
        ];
    }
}
