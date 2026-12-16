<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Who sells: the store identity from the cpanel store settings, shown to buyers in the storefront
 * footer and the order e-mails. Shopper forgets a setting's cache when the cpanel saves it.
 */
final class StoreIdentity
{
    private const array KEYS = [
        'name',
        'legal_name',
        'street_address',
        'city',
        'state',
        'postal_code',
        'email',
        'phone_number',
    ];

    /**
     * @return array{name: string, legal_name: string|null, address: string|null, email: string|null, phone: string|null}
     */
    public static function current(): array
    {
        $raw = resolve(StoreSettings::class)->many(self::KEYS, ttl: 600);
        $get = static function (string $key) use ($raw): ?string {
            $value = $raw[$key] ?? null;

            return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
        };

        $name = $get('name') ?? (string) config('app.name');
        $legalName = $get('legal_name');
        $address = implode(', ', array_filter([
            $get('street_address'),
            $get('city'),
            $get('state'),
            $get('postal_code'),
        ]));

        return [
            'name' => $name,
            'legal_name' => $legalName !== $name ? $legalName : null,
            'address' => $address !== '' ? $address : null,
            'email' => $get('email'),
            'phone' => $get('phone_number'),
        ];
    }
}
