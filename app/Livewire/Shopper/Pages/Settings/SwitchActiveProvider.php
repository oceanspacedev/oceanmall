<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\Pages\Settings;

use App\Models\User;
use App\Support\ActiveProvider;
use App\Support\OperatorSwitch;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Shopper\Core\Models\Setting;

/**
 * "Ganti Penyedia Aktif" on Settings › Payment methods and Carriers. Offers
 * only providers that can sell now (switch on and configured) or none, asks
 * for confirmation, and logs who switched from what to what. Which provider
 * sells stays ActiveProvider's decision.
 */
final class SwitchActiveProvider
{
    private const COPY = [
        OperatorSwitch::PAYMENT => [
            'none' => 'Manual / Nonaktifkan Penyedia Online',
            'heading' => 'Pilih Penyedia Pembayaran Aktif',
            'effect' => 'Checkout langsung memakai penyedia ini untuk pesanan baru dan berhenti menawarkan metode pembayaran penyedia lain.',
            'field' => 'Penyedia Pembayaran',
            'done' => 'Penyedia pembayaran aktif diperbarui.',
        ],
        OperatorSwitch::SHIPPING => [
            'none' => 'Manual / Zona Pengiriman Saja',
            'heading' => 'Pilih Penyedia Pengiriman Aktif',
            'effect' => 'Checkout langsung mengambil tarif ongkir dari penyedia ini untuk pesanan baru dan berhenti menawarkan kurir penyedia lain.',
            'field' => 'Penyedia Pengiriman',
            'done' => 'Penyedia pengiriman aktif diperbarui.',
        ],
    ];

    public static function action(string $section): Action
    {
        $copy = self::COPY[$section];
        $options = self::options($section);
        $current = self::current($section);

        return Action::make('switchProvider')
            ->label('Ganti Penyedia Aktif')
            ->color('gray')
            ->authorize('access_setting')
            ->requiresConfirmation()
            ->modalHeading($copy['heading'])
            ->modalDescription($copy['effect'].' Pesanan yang sudah berjalan tetap diselesaikan penyedia lamanya. Hanya penyedia yang aktif dan kuncinya sudah terpasang yang bisa dipilih.')
            ->modalSubmitActionLabel('Ya, ganti penyedia')
            ->schema([
                Select::make('provider')
                    ->label($copy['field'])
                    ->options($options)
                    ->default(array_key_exists($current, $options) ? $current : null)
                    ->required(),
            ])
            ->action(static function (array $data) use ($section, $copy): void {
                $provider = strtolower(trim((string) ($data['provider'] ?? '')));

                if (! array_key_exists($provider, self::options($section))) {
                    Notification::make()
                        ->title('Penyedia belum siap dipakai.')
                        ->body('Aktifkan penyedia dan pasang kuncinya terlebih dahulu.')
                        ->danger()
                        ->send();

                    return;
                }

                $from = self::replace($section, $provider);
                Cache::forget("shopper-setting.active_{$section}_provider");

                /** @var User $actor */
                $actor = Auth::user();
                Log::notice('Active provider switched from cpanel.', [
                    'section' => $section,
                    'from' => $from,
                    'to' => $provider,
                    'user_id' => $actor->id,
                    'user_email' => $actor->email,
                ]);

                Notification::make()->title($copy['done'])->success()->send();
            });
    }

    /**
     * Writes the new provider under the setting row's lock and returns the
     * provider it replaced: concurrent switches queue on the row, so each
     * one replaces what the previous one committed.
     */
    private static function replace(string $section, string $provider): string
    {
        return DB::transaction(static function () use ($section, $provider): string {
            $key = "active_{$section}_provider";
            Setting::query()->firstOrCreate(['key' => $key], ['display_name' => 'Active '.ucfirst($section).' Provider']);
            $setting = Setting::query()->where('key', $key)->lockForUpdate()->firstOrFail();
            $family = ActiveProvider::familyFromStored($section, $setting->value);

            $setting->forceFill(['value' => $provider, 'locked' => true])->save();

            return $family === null || $family === 'manual' ? 'none' : $family;
        });
    }

    /** @return array<string, string> */
    private static function options(string $section): array
    {
        $options = ['none' => self::COPY[$section]['none']];

        foreach (ActiveProvider::configuredFamilies($section) as $family) {
            $options[$family] = Str::headline($family);
        }

        return $options;
    }

    private static function current(string $section): string
    {
        $family = ActiveProvider::family($section);

        return $family === null || $family === 'manual' ? 'none' : $family;
    }
}
