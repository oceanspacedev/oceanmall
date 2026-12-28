<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages\Settings;

use App\Shipping\ShippingCapabilities;
use App\Support\ActiveProvider;
use App\Support\OperatorSwitch;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\KeyValue;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Mckenziearts\Icons\Untitledui\Enums\Untitledui;
use Shopper\Core\Models\Carrier;
use Shopper\Shipping\Facades\Shipping;
use Shopper\Shipping\Services\CarrierRateService;
use Throwable;

class Carriers extends \Shopper\Livewire\Pages\Settings\Carriers
{
    public function exception(Throwable $e, callable $stopPropagation): void
    {
        if ($e instanceof \Exception) {
            parent::exception($e, $stopPropagation);
        }
    }

    public function switchProviderAction(): Action
    {
        return SwitchActiveProvider::action(OperatorSwitch::SHIPPING);
    }

    public function table(Table $table): Table
    {
        $isDriverReady = static function (Carrier $record): bool {
            $code = trim((string) $record->driver);

            if ($code === '' || $code === 'manual') {
                return true;
            }

            if (array_key_exists($code, resolve(ShippingCapabilities::class)->quoteChains())) {
                return true;
            }

            if (! OperatorSwitch::switchedOn(OperatorSwitch::SHIPPING, $code)) {
                return false;
            }

            try {
                return resolve(CarrierRateService::class)->isDriverConfigured($record);
            } catch (Throwable) {
                return false;
            }
        };

        return $table
            ->query(Carrier::query()->latest())
            ->headerActions([
                $this->switchProviderAction(),
            ])
            ->columns([
                ImageColumn::make('logo')
                    ->label(__('shopper::forms.label.logo'))
                    ->imageWidth(72)
                    ->imageHeight(36)
                    ->extraImgAttributes(['class' => 'om-provider-logo'])
                    ->getStateUsing(static fn (Carrier $record): ?string => resolve(CarrierRateService::class)->getLogoUrl($record))
                    ->defaultImageUrl(shopper_fallback_url()),
                TextColumn::make('name')
                    ->label(__('shopper::forms.label.name'))
                    ->sortable()
                    ->searchable(),
                TextColumn::make('driver')
                    ->label(__('shopper::forms.label.driver'))
                    ->badge()
                    ->formatStateUsing(static function (?string $state): string {
                        if (! $state) {
                            return __('shopper::words.manual');
                        }

                        try {
                            return Shipping::driver($state)->name();
                        } catch (Throwable) {
                            return $state;
                        }
                    })
                    ->color(static fn (?string $state, Carrier $record): string => match (true) {
                        $state === null || $state === 'manual' => 'gray',
                        $isDriverReady($record) => 'success',
                        default => 'warning',
                    }),
                TextColumn::make('provider_status')
                    ->label('Status Penyedia')
                    ->badge()
                    ->state(static function (Carrier $record) use ($isDriverReady): string {
                        $driver = $record->driver ?: 'manual';

                        if ($driver === 'manual') {
                            return 'Aktif';
                        }

                        if (! $isDriverReady($record)) {
                            return 'Nonaktif';
                        }

                        return ActiveProvider::allows(OperatorSwitch::SHIPPING, $driver) ? 'Aktif' : 'Standby';
                    })
                    ->color(static fn (string $state): string => match ($state) {
                        'Aktif' => 'success',
                        'Standby' => 'warning',
                        default => 'gray',
                    }),
                ToggleColumn::make('is_enabled')
                    ->label(__('shopper::forms.label.status'))
                    ->beforeStateUpdated(fn (): mixed => $this->authorize('access_setting')),
            ])
            ->recordActions([
                EditAction::make('edit')
                    ->label(__('shopper::forms.actions.edit'))
                    ->icon(Untitledui::Edit03)
                    ->iconButton()
                    ->authorize('access_setting')
                    ->modalWidth(Width::ExtraLarge)
                    ->schema($this->getCarrierFormSchema())
                    ->mutateRecordDataUsing(static function (array $data): array {
                        if (is_string($data['metadata'] ?? null)) {
                            $decoded = json_decode($data['metadata'], true);
                            $data['metadata'] = is_array($decoded) ? $decoded : [];
                        } elseif (! is_array($data['metadata'] ?? null)) {
                            $data['metadata'] = [];
                        }

                        // Settings a provider keeps in a list or a group of their own have no text field.
                        $data['metadata'] = array_filter($data['metadata'], self::isPlainSetting(...));

                        return $data;
                    })
                    ->mutateDataUsing(static function (array $data, Carrier $record): array {
                        $data['metadata'] = [
                            ...($data['metadata'] ?? []),
                            ...self::nestedSettings($record),
                        ];

                        return $data;
                    }),
                DeleteAction::make('delete')
                    ->label(__('shopper::forms.actions.delete'))
                    ->icon(Untitledui::Trash03)
                    ->authorize('access_setting')
                    ->iconButton(),
            ])
            ->emptyStateIcon(Untitledui::Truck);
    }

    /** @return array<string, mixed> */
    private static function nestedSettings(?Carrier $carrier): array
    {
        $stored = $carrier?->metadata;

        return is_array($stored)
            ? array_filter($stored, static fn (mixed $value): bool => ! self::isPlainSetting($value))
            : [];
    }

    private static function isPlainSetting(mixed $value): bool
    {
        return $value === null || is_scalar($value);
    }

    protected function getCarrierFormSchema(): array
    {
        return array_merge(parent::getCarrierFormSchema(), [
            KeyValue::make('metadata')
                ->label('Metadata Kurir')
                ->keyLabel('Kunci (mis. courier_code)')
                ->valueLabel('Nilai')
                ->rule(static fn (?Carrier $record): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                    $taken = array_intersect(array_column((array) $value, 'key'), array_keys(self::nestedSettings($record)));

                    if ($taken !== []) {
                        $fail('Kunci "'.implode('", "', $taken).'" sudah dipakai pengaturan penyedia. Pakai nama lain.');
                    }
                })
                ->default([]),
        ]);
    }
}
