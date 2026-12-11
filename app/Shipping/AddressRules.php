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
    /**
     * Turn "+62 812-3456-7890", "62812…" and "(0812) 3456.7890" into
     * "081234567890" before validation.
     */
    public static function normalizePhone(Request $request): void
    {
        $phone = $request->input('phone_number');

        if (is_string($phone)) {
            $request->merge(['phone_number' => preg_replace('/^\+?620?/', '0', preg_replace('/[\s().-]+/', '', $phone))]);
        }
    }

    /**
     * @return array<string, list<string>>
     */
    public static function rules(bool $phoneRequired = true): array
    {
        return [
            'postal_code' => ['required', 'string', 'digits:5'],
            'phone_number' => [$phoneRequired ? 'required' : 'nullable', 'string', 'regex:/^0[1-9][0-9]{6,13}$/'],
        ];
    }
}
