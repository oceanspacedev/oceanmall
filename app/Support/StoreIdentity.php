<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Who sells: the store identity from the cpanel store settings, shown to buyers in the storefront
 * footer and the order e-mails. Shopper forgets a setting's cache when the cpanel saves it.
 */
final class StoreIdentity
{
    /**
     * @return array{name: string, legal_name: string|null, address: string|null, email: string|null, phone: string|null}
     */
    public static function current(): array
    {
        $name = self::setting('name') ?? (string) config('app.name');
        $legalName = self::setting('legal_name');
        $address = implode(', ', array_filter([
            self::setting('street_address'),
            self::setting('city'),
            self::setting('state'),
            self::setting('postal_code'),
        ]));

        return [
            'name' => $name,
            'legal_name' => $legalName !== $name ? $legalName : null,
            'address' => $address !== '' ? $address : null,
            'email' => self::setting('email'),
            'phone' => self::setting('phone_number'),
        ];
    }

    private static function setting(string $key): ?string
    {
        $value = shopper_setting($key);

        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }
}
