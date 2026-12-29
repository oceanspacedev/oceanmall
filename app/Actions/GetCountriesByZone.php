<?php

declare(strict_types=1);

namespace App\Actions;

use App\DTO\CountryByZoneData;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Shopper\Core\Models\Country;
use Shopper\Core\Models\Zone;

final class GetCountriesByZone
{
    public const string CACHE_KEY = 'countries_by_zone';

    public const int CACHE_TTL = 7200;

    /** @var array<string, Collection<int, CountryByZoneData>> */
    private array $memo = [];

    /** Every language's copy: the panel that changes a zone may run in another one than the shop (Shopper's SetLocale). */
    public static function flush(): void
    {
        $locales = [app()->getLocale(), config('app.locale'), config('app.fallback_locale'), ...array_keys((array) config('shopper.admin.locales', []))];
        foreach (array_unique(array_filter($locales, is_string(...))) as $locale) {
            Cache::forget(self::CACHE_KEY.'_'.$locale);
        }

        if (app()->resolved(self::class)) {
            app()->make(self::class)->clearMemo();
        }
    }

    public function clearMemo(): void
    {
        $this->memo = [];
    }

    /**
     * @return Collection<int, CountryByZoneData>
     */
    public function handle(): Collection
    {
        $cacheKey = self::CACHE_KEY.'_'.app()->getLocale();

        if (! app()->runningUnitTests() && isset($this->memo[$cacheKey])) {
            return $this->memo[$cacheKey];
        }

        $rows = Cache::remember($cacheKey, self::CACHE_TTL, fn (): array => Zone::query()
            ->with(['currency', 'countries'])
            ->scopes('enabled')
            ->get()
            ->flatMap(fn (Zone $zone) => $zone->countries->map(fn (Country $country): array => [
                'zone_id' => $zone->id,
                'zone_name' => $zone->name,
                'zone_code' => $zone->code,
                'country_id' => $country->id,
                'country_name' => $country->name,
                'country_code' => $country->cca2,
                'country_flag' => $country->svg_flag,
                'currency_code' => $zone->currency->code,
            ]))
            ->values()
            ->all());

        $collection = collect($rows)->map(fn (array $row): CountryByZoneData => CountryByZoneData::fromArray($row));

        if (! app()->runningUnitTests()) {
            $this->memo[$cacheKey] = $collection;
        }

        return $collection;
    }
}
