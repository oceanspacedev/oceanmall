<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Single source of truth for resolving OceanMall's public media disk,
 * private customer-document disk (payment proofs, return evidence), and
 * Livewire temporary upload disk across local dev and stateless S3 clusters.
 */
final class StorageDisk
{
    /**
     * Public storefront & cPanel media disk (products, variants, brands,
     * categories, collections, store logo/cover, staff avatars).
     */
    public static function media(): string
    {
        $disk = (string) config('shopper.media.storage.disk_name', '');
        if ($disk !== '') {
            return $disk;
        }

        $default = (string) config('filesystems.default', 'local');

        return $default === 'local' ? 'public' : $default;
    }

    /**
     * Private document disk for sensitive customer uploads (bank transfer
     * payment proofs, return/RMA evidence photos). Always served through
     * authenticated Laravel controllers, never exposed as public URLs.
     */
    public static function private(): string
    {
        $disk = (string) config('filesystems.private_disk', '');

        return $disk !== '' ? $disk : (string) config('filesystems.default', 'local');
    }

    /**
     * Disk used by Livewire/Filament temporary file uploads in /cpanel.
     * On multi-node deployments this must point to S3 (s3 / s3_private) so
     * temporary uploads survive requests hitting different app servers.
     */
    public static function temporaryUpload(): string
    {
        $disk = (string) config('livewire.temporary_file_upload.disk', '');

        return $disk !== '' ? $disk : (string) config('filesystems.default', 'local');
    }

    public static function driver(string $disk): string
    {
        return (string) config("filesystems.disks.{$disk}.driver", '');
    }

    public static function isS3(string $disk): bool
    {
        return self::driver($disk) === 's3';
    }

    public static function isLocal(string $disk): bool
    {
        return self::driver($disk) === 'local';
    }

    /**
     * Options passed to UploadedFile::store() for private documents.
     *
     * @return array{disk: string, visibility: string}
     */
    public static function privateStoreOptions(?string $disk = null): array
    {
        return [
            'disk' => $disk ?? self::private(),
            'visibility' => 'private',
        ];
    }

    /**
     * Stream a private stored object through an authenticated controller
     * cleanly across local and S3/R2/MinIO disks with strict no-store headers.
     *
     * @param  array<string, string>  $headers
     */
    public static function streamPrivate(string $disk, string $path, ?string $name = null, array $headers = []): StreamedResponse
    {
        $storage = Storage::disk($disk);
        abort_unless($path !== '' && $storage->exists($path), 404);

        return $storage->response($path, $name, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            ...$headers,
        ]);
    }
}
