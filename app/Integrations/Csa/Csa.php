<?php

declare(strict_types=1);

namespace App\Integrations\Csa;

use App\Integrations\Csa\Support\CsaSettings;

final class Csa
{
    public const CODE = 'csa';

    public static function baseUrl(): string
    {
        return rtrim(trim((string) config('csa.base_url', '')), '/');
    }

    public static function secretKey(): string
    {
        return trim((string) config('csa.secret_key', ''));
    }

    public static function configured(): bool
    {
        return self::baseUrl() !== '' && self::secretKey() !== '';
    }

    /**
     * Active when credentials exist AND neither config('csa.enabled') nor the
     * cPanel operator switch has turned CSA off.
     */
    public static function enabled(): bool
    {
        if (config('csa.enabled') === false) {
            return false;
        }

        if (! self::configured()) {
            return false;
        }

        return resolve(CsaSettings::class)->isEnabled();
    }

    public static function endpoint(string $apiType): string
    {
        $path = match ($apiType) {
            'bso_x' => (string) config('csa.endpoints.bso_x', '/bso_x'),
            default => (string) config('csa.endpoints.bjual_x', '/bjual_x'),
        };

        return self::baseUrl().'/'.ltrim($path, '/');
    }
}
