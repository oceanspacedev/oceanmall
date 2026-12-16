<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Versioned cache for public read-only storefront / mobile catalog responses
 * and shared layout lookups (channels, tax labels, footer catalog, sitemap).
 *
 * Bumping a namespace version invalidates every key under it in O(1) without
 * requiring cache tags (works identically on Redis, database, file, and array
 * cache stores). Disabled in PHPUnit (`runningUnitTests()`) so unit tests that
 * seed or mutate rows via `DB::table()` never observe stale cached payloads.
 */
final class CatalogCache
{
    public const string CATALOG = 'catalog';

    public const string COMMERCE = 'commerce';

    public const string TAX = 'tax';

    private const string VERSION_PREFIX = 'oceanmall.cv.v1.';

    /** @var array<string, int> */
    private array $versions = [];

    /** @var array<string, mixed> */
    private array $values = [];

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function remember(string $namespace, string $key, int $ttlSeconds, Closure $callback): mixed
    {
        if (app()->runningUnitTests() || $ttlSeconds <= 0) {
            return $callback();
        }

        return resolve(self::class)->rememberInRequest($namespace, $key, $ttlSeconds, $callback);
    }

    public static function version(string $namespace): int
    {
        return resolve(self::class)->versionInRequest($namespace);
    }

    public static function bump(string $namespace): void
    {
        resolve(self::class)->bumpInRequest($namespace);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function rememberInRequest(string $namespace, string $key, int $ttlSeconds, Closure $callback): mixed
    {
        $version = $this->versionInRequest($namespace);
        $fullKey = "oceanmall.cc.v1.{$namespace}.v{$version}.{$key}";

        if (array_key_exists($fullKey, $this->values)) {
            return $this->values[$fullKey];
        }

        $boxed = Cache::remember($fullKey, $ttlSeconds, static fn (): array => ['v' => $callback()]);
        $value = is_array($boxed) && array_key_exists('v', $boxed) ? $boxed['v'] : $callback();

        $this->values[$fullKey] = $value;

        return $value;
    }

    public function versionInRequest(string $namespace): int
    {
        if (array_key_exists($namespace, $this->versions)) {
            return $this->versions[$namespace];
        }

        $key = self::VERSION_PREFIX.$namespace;
        $val = Cache::get($key);

        if (is_int($val) || is_numeric($val)) {
            return $this->versions[$namespace] = (int) $val;
        }

        Cache::forever($key, 1);

        return $this->versions[$namespace] = 1;
    }

    public function bumpInRequest(string $namespace): void
    {
        unset($this->versions[$namespace]);
        $prefix = "oceanmall.cc.v1.{$namespace}.";
        foreach (array_keys($this->values) as $k) {
            if (str_starts_with($k, $prefix)) {
                unset($this->values[$k]);
            }
        }

        $key = self::VERSION_PREFIX.$namespace;
        if (Cache::add($key, 2)) {
            return;
        }

        try {
            Cache::increment($key);
        } catch (\Throwable) {
            Cache::forever($key, $this->versionInRequest($namespace) + 1);
        }
    }
}
