<?php

declare(strict_types=1);

namespace App\Integrations\Komerce\Support;

use Illuminate\Support\Arr;

final class KomercePaymentAmount
{
    public static function rupiah(mixed $value): ?int
    {
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }

    /** @param  array<string, mixed>  $response */
    public static function fromStatus(array $response, string $provider): ?int
    {
        // An invalid official field must not be rescued by a legacy alias.
        // original_amount is what we requested, not evidence of what was paid.
        $paths = $provider === 'qrisly'
            ? ['data.amount', 'data.final_amount', 'amount', 'final_amount', 'paid_amount']
            : ['data.amount', 'amount'];

        foreach ($paths as $path) {
            if (Arr::has($response, $path)) {
                return self::rupiah(data_get($response, $path));
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $response */
    public static function fromGeneratedQr(array $response): ?int
    {
        return self::rupiah(data_get($response, 'data.final_amount', $response['final_amount'] ?? null));
    }
}
