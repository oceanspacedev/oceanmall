<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Shopper\Core\Models\Setting;
use Throwable;

/**
 * Batched, null-safe reader for Shopper's `sh_settings` table.
 *
 * Shopper's `shopper_setting()` calls `Cache::remember()`, which treats a
 * missing (`null`) setting as a permanent cache miss: every call hits both the
 * cache store and `sh_settings` again, then writes `null` back to the cache.
 * This helper boxes values as `['v' => $value]` so absent settings cache cleanly,
 * batches multi-key reads into a single query, and memoizes within the current
 * request (registered as a scoped container binding, so Octane resets it per
 * request and `Setting` model events flush it immediately on write).
 */
final class StoreSettings
{
    private const string CACHE_PREFIX = 'oceanmall.setting.v1.';

    /** @var array<string, array{v: mixed}> */
    private array $memo = [];

    /**
     * Read multiple settings at once (1 cache batch + at most 1 DB query).
     *
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public function many(array $keys, int $ttl = 300): array
    {
        $keys = array_values(array_unique(array_filter($keys, static fn (string $k): bool => $k !== '')));
        if ($keys === []) {
            return [];
        }

        // In unit tests, DB::table() updates may bypass Eloquent events; read directly
        // in one batch query without cross-request cache pollution.
        if (app()->runningUnitTests()) {
            return $this->fetchFromDb($keys);
        }

        $result = [];
        $needCache = [];

        foreach ($keys as $key) {
            if (array_key_exists($key, $this->memo)) {
                $result[$key] = $this->memo[$key]['v'];
            } else {
                $needCache[] = $key;
            }
        }

        if ($needCache === []) {
            return $result;
        }

        $cacheKeys = array_map(static fn (string $k): string => self::cacheKey($k), $needCache);
        $cached = Cache::many($cacheKeys);
        $missing = [];

        foreach ($needCache as $key) {
            $box = $cached[self::cacheKey($key)] ?? null;
            if (is_array($box) && array_key_exists('v', $box)) {
                $this->memo[$key] = $box;
                $result[$key] = $box['v'];
            } else {
                $missing[] = $key;
            }
        }

        if ($missing !== []) {
            $fetched = $this->fetchFromDb($missing);
            $toCache = [];

            foreach ($missing as $key) {
                $box = ['v' => $fetched[$key] ?? null];
                $this->memo[$key] = $box;
                $result[$key] = $box['v'];
                $toCache[self::cacheKey($key)] = $box;
            }

            if ($ttl > 0 && $toCache !== []) {
                Cache::putMany($toCache, $ttl);
            }
        }

        return $result;
    }

    public function get(string $key, int $ttl = 300): mixed
    {
        return $this->many([$key], $ttl)[$key] ?? null;
    }

    /**
     * Short-TTL lookup for operator toggles (e.g. active_*_provider) that must
     * reflect cpanel switches almost immediately while avoiding per-request DB storms.
     */
    public function fresh(string $key, int $ttl = 5): mixed
    {
        return $this->get($key, $ttl);
    }

    public function flush(?string $key = null): void
    {
        if ($key !== null && $key !== '') {
            unset($this->memo[$key]);
            Cache::forget(self::cacheKey($key));
            Cache::forget("shopper-setting.{$key}");

            return;
        }

        foreach (array_keys($this->memo) as $k) {
            Cache::forget(self::cacheKey($k));
        }

        $this->memo = [];
    }

    private static function cacheKey(string $key): string
    {
        return self::CACHE_PREFIX.$key;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function fetchFromDb(array $keys): array
    {
        try {
            $rows = Setting::query()
                ->whereIn('key', $keys)
                ->get(['key', 'value']);
        } catch (Throwable) {
            return array_fill_keys($keys, null);
        }

        $out = array_fill_keys($keys, null);
        foreach ($rows as $row) {
            $out[(string) $row->key] = $row->value;
        }

        return $out;
    }
}
