<?php

declare(strict_types=1);

namespace App\Integrations\Komerce\Shipping;

/**
 * Maps checkout / Cost courier codes onto Shipping Delivery store-order names.
 *
 * Store Order expects `shipping` like "JNE" and `shipping_type` like "REG",
 * not the Cost API display name ("Jalur Nugraha Ekakurir") or a Shopper
 * service label stored in `name`.
 */
final class RajaOngkirCourier
{
    /**
     * Stamp a selected checkout rate with Delivery store-order field names so
     * Komerce Delivery issues the AWB; Shopper only records the result.
     * (Formerly CreateOrder::officialDeliveryRate, now reached through the
     * drivers' NormalizesSelectedRates contract.)
     *
     * @param  array<string, mixed>  $rate
     * @return array<string, mixed>
     */
    public static function deliveryRate(array $rate, int $cost): array
    {
        if ($rate === [] || $cost < 1) {
            return $rate;
        }

        $string = static function (string $key) use ($rate): ?string {
            $value = $rate[$key] ?? null;

            return is_scalar($value) && $value !== '' ? (string) $value : null;
        };

        $carrierCode = $string('carrier_code');
        $service = $string('service_name') ?? $string('service_code') ?? $string('id');
        $source = strtolower((string) ($string('provider') ?? $string('source') ?? ''));

        if (in_array($source, ['shipping_delivery', 'komship'], true)) {
            $deliveryShippingName = $string('shipping_name');
            $rawService = trim((string) $service);
            if (str_contains($rawService, ':')) {
                $rawService = trim(explode(':', $rawService, 2)[1] ?? $rawService);
            }

            $rate['shipping_name'] = $deliveryShippingName !== null
                ? trim($deliveryShippingName)
                : self::deliveryName($carrierCode, $string('carrier_name'));
            $rate['service_name'] = $rawService !== ''
                ? $rawService
                : self::deliveryService($service, $carrierCode ?? $rate['shipping_name']);
        } else {
            $rate['shipping_name'] = self::deliveryName($carrierCode, $string('carrier_name'));
            $rate['service_name'] = self::deliveryService($service, $carrierCode ?? $rate['shipping_name']);
        }

        $rate['shipping_cost'] = $cost;
        $rate['shipping_cashback'] = (int) ($rate['shipping_cashback'] ?? 0);
        $rate['service_fee'] = (int) ($rate['service_fee'] ?? 0);

        return $rate;
    }

    public static function deliveryName(?string $carrierCode, ?string $fallbackName = null): string
    {
        $code = strtolower(trim((string) $carrierCode));

        if (str_contains($code, ':')) {
            $code = trim(explode(':', $code, 2)[0] ?? $code);
        }

        $mapped = match ($code) {
            'jne' => 'JNE',
            'jnt', 'j&t' => 'JNT',
            'sicepat' => 'SICEPAT',
            'ide', 'idexpress' => 'IDEXPRESS',
            'sap' => 'SAP',
            'spx', 'shopee', 'shopee express' => 'SPX',
            'gosend' => 'GOSEND',
            'anteraja' => 'ANTERAJA',
            'pos' => 'POS',
            'tiki' => 'TIKI',
            'lion' => 'LION',
            'ninja' => 'NINJA',
            'wahana' => 'WAHANA',
            'rpx' => 'RPX',
            'ncs' => 'NCS',
            default => '',
        };

        if ($mapped !== '') {
            return $mapped;
        }

        $fallback = strtoupper(trim((string) $fallbackName));

        if ($fallback !== '' && ! in_array($fallback, ['STD', 'EZ', 'REG', 'YES', 'OKE', 'CTC', 'CTCYES', 'SIUNT', 'GOKIL', 'EXPRESS'], true)) {
            return $fallback;
        }

        return strtoupper($code);
    }

    public static function deliveryService(?string $service, ?string $carrierCode = null): string
    {
        $raw = trim((string) $service);
        $extractedCarrier = null;

        if (str_contains($raw, ':')) {
            [$prefix, $suffix] = explode(':', $raw, 2);
            $extractedCarrier = trim($prefix);
            $raw = trim($suffix);
        }

        $normalized = strtoupper((string) preg_replace('/\s+/', ' ', $raw));
        $carrier = self::deliveryName($carrierCode ?? $extractedCarrier);

        if ($normalized === 'SPX STANDARD') {
            return 'SPXSTD';
        }

        return match ($carrier) {
            'SPX' => match ($normalized) {
                'STANDARD', 'STD', 'REG', 'REGULER' => 'SPXSTD',
                default => $normalized,
            },
            'JNT' => match ($normalized) {
                'REG', 'REGULER' => 'EZ',
                default => $normalized,
            },
            'SAP' => match ($normalized) {
                'REG', 'REGULER' => 'UDRREG',
                'CARGO' => 'DRGREG',
                default => $normalized,
            },
            'NINJA' => match ($normalized) {
                'REG', 'REGULER', 'STD' => 'STANDARD',
                default => $normalized,
            },
            'LION' => match ($normalized) {
                'REG', 'REGULER' => 'REGPACK',
                'CARGO' => 'BIGPACK',
                default => $normalized,
            },
            default => $normalized,
        };
    }

    /**
     * Prioritized list of Delivery API `service_name` values (uppercased) that
     * correspond to a Cost API / checkout service code for a given carrier.
     *
     * Exact match comes first; carrier-specific Cost -> Delivery aliases observed
     * from live RajaOngkir Cost and Komerce Delivery APIs follow as fallbacks
     * (e.g., JNE REG -> JNEFlat, JNE JTR -> JTR23, IDEXPRESS STD -> IDFLAT,
     * SPX "SPX Standard" -> SPXSTD).
     *
     * @return list<string>
     */
    public static function deliveryServiceCandidates(?string $service, ?string $carrierCode = null): array
    {
        $raw = trim((string) $service);
        $extractedCarrier = null;

        if (str_contains($raw, ':')) {
            [$prefix, $suffix] = explode(':', $raw, 2);
            $extractedCarrier = trim($prefix);
            $raw = trim($suffix);
        }

        $carrier = self::deliveryName($carrierCode ?? $extractedCarrier);
        $primary = self::deliveryService($raw, $carrier);

        if ($primary === '') {
            return [];
        }

        $aliases = match ($carrier) {
            'JNE' => match ($primary) {
                'REG', 'CTC' => ['REG', 'REG23', 'REG19', 'JNEFLAT'],
                'JNEFLAT' => ['JNEFLAT', 'REG', 'REG23'],
                'JTR' => ['JTR', 'JTR23', 'JTR18'],
                'YES', 'CTCYES' => ['YES', 'YES23', 'YES19'],
                default => [],
            },
            'IDEXPRESS' => match ($primary) {
                'STD', 'REG', 'REGULER' => ['STD', 'IDFLAT', 'REG'],
                'IDFLAT' => ['IDFLAT', 'STD'],
                'IDTRUCK' => ['IDTRUCK'],
                default => [],
            },
            'SPX' => match ($primary) {
                'SPXSTD', 'SPX STANDARD', 'STANDARD', 'STD', 'REG', 'REGULER' => ['SPXSTD'],
                default => [],
            },
            'SAP' => match ($primary) {
                'UDRREG', 'REG', 'REGULER' => ['UDRREG'],
                'DRGREG', 'CARGO' => ['DRGREG'],
                default => [],
            },
            'JNT' => match ($primary) {
                'EZ', 'REG', 'REGULER' => ['EZ'],
                default => [],
            },
            'SICEPAT' => match ($primary) {
                'REG', 'SIUNT' => ['REG', 'SIUNT'],
                'GOKIL' => ['GOKIL'],
                default => [],
            },
            'LION' => match ($primary) {
                'REGPACK', 'REG', 'REGULER', 'STANDARD' => ['REGPACK', 'STANDARD'],
                'BIGPACK', 'CARGO' => ['BIGPACK'],
                default => [],
            },
            'NINJA' => match ($primary) {
                'STANDARD', 'REG', 'REGULER', 'STD' => ['STANDARD'],
                default => [],
            },
            default => [],
        };

        return array_values(array_unique(array_filter([$primary, ...$aliases], static fn (string $value): bool => $value !== '')));
    }
}
