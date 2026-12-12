<?php

declare(strict_types=1);

namespace App\Shipping;

use Illuminate\Http\Request;

/**
 * Receiver phone and postal code of a shipping address: one rule for web and
 * app checkout and both address books. The phone is stored the way the
 * courier booking takes it (KomerceDeliveryFulfillment: 0 or 62, then 7 to
 * 14 digits), so a paid order is never refused for its receiver phone.
 */
final class AddressRules
{
    private const string PHONE_PATTERN = '/^0[1-9][0-9]{6,13}$/';

    /**
     * Turn "+62 812-3456-7890", "62812…" and "(0812) 3456.7890" into
     * "081234567890" before validation.
     */
    public static function normalizePhone(Request $request): void
    {
        $phone = $request->input('phone_number');

        if (is_string($phone)) {
            $request->merge(['phone_number' => self::clean($phone)]);
        }
    }

    /**
     * The receiver phone written the way the courier takes it, or null when
     * it is none (missing, or saved before this rule).
     */
    public static function phone(mixed $phone): ?string
    {
        if (! is_string($phone)) {
            return null;
        }

        $phone = self::clean($phone);

        return preg_match(self::PHONE_PATTERN, $phone) === 1 ? $phone : null;
    }

    public static function phoneMessage(): string
    {
        return __('Nomor HP penerima belum valid. Lengkapi alamat pengiriman dengan nomor HP aktif, contoh 081234567890.');
    }

    /**
     * What a courier cannot book about a shipping address saved before these
     * rules (address book row, checkout state), by field: the buyer edits
     * the address before anything is paid.
     *
     * @param  array<string, mixed>  $address
     * @return array<string, string>
     */
    public static function errors(array $address): array
    {
        $postalCode = $address['postal_code'] ?? null;

        return array_filter([
            'phone_number' => self::phone($address['phone_number'] ?? null) === null ? self::phoneMessage() : null,
            'postal_code' => is_scalar($postalCode) && preg_match('/^[0-9]{5}$/', trim((string) $postalCode)) === 1
                ? null
                : __('Kode pos penerima belum valid. Lengkapi alamat pengiriman dengan kode pos 5 angka, contoh 45153.'),
        ]);
    }

    /**
     * @return array<string, list<string>>
     */
    public static function rules(bool $phoneRequired = true): array
    {
        return [
            'postal_code' => ['required', 'string', 'digits:5'],
            'phone_number' => [$phoneRequired ? 'required' : 'nullable', 'string', 'regex:'.self::PHONE_PATTERN],
        ];
    }

    private static function clean(string $phone): string
    {
        return (string) preg_replace('/^\+?620?/', '0', (string) preg_replace('/[\s().-]+/', '', $phone));
    }
}
