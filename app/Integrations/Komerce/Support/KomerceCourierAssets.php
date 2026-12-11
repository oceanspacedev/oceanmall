<?php

declare(strict_types=1);

namespace App\Integrations\Komerce\Support;

final class KomerceCourierAssets
{
    /**
     * Official Komerce / Komship CDN logos, as served on the Komerce
     * collaborator expedition page. Only URLs that resolve are listed; other
     * couriers fall back to public/images/couriers.
     *
     * @var array<string, string>
     */
    private const LOGOS = [
        'jne' => 'https://storage.googleapis.com/komship-bucket/shipment/jne-logo.png',
        'jnt' => 'https://storage.googleapis.com/komerce/assets/illustration/JNT.png',
        'j&t' => 'https://storage.googleapis.com/komerce/assets/illustration/JNT.png',
        'sicepat' => 'https://storage.googleapis.com/komship-bucket/shipment/sicepat-logo.png',
        'idexpress' => 'https://storage.googleapis.com/komship-bucket/shipment/idexpress-logo.png',
        'ide' => 'https://storage.googleapis.com/komship-bucket/shipment/idexpress-logo.png',
        'sap' => 'https://storage.googleapis.com/komship-bucket/shipment/sap-express-logo.png',
        'ninja' => 'https://storage.googleapis.com/komerce/assets/illustration/NINJA.png',
        'lion' => 'https://storage.googleapis.com/komerce/assets/logo/lion-parcel.svg',
        'gosend' => 'https://storage.googleapis.com/komerce/assets/illustration/gosend.svg',
        'spx' => 'https://storage.googleapis.com/komerce/assets/spx-png.png',
    ];

    public static function logoUrl(?string $carrierCode): ?string
    {
        if ($carrierCode === null || trim($carrierCode) === '') {
            return null;
        }

        $normalized = strtolower(trim($carrierCode));

        return self::LOGOS[$normalized] ?? null;
    }

    /**
     * Whether a URL points at the Komerce / Komship CDN.
     */
    public static function isProviderUrl(string $url): bool
    {
        return str_starts_with($url, 'https://storage.googleapis.com/komship-bucket/')
            || str_starts_with($url, 'https://storage.googleapis.com/komerce/');
    }
}
