<?php

$defaultDisk = env('FILESYSTEM_DISK', 'local');
$privateBucket = env('AWS_PRIVATE_BUCKET');
$defaultPrivateDisk = env('PRIVATE_FILESYSTEM_DISK')
    ?: ($privateBucket ? 's3_private' : $defaultDisk);

$s3Endpoint = env('AWS_ENDPOINT');
$s3PrivateEndpoint = env('AWS_PRIVATE_ENDPOINT', $s3Endpoint);

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Set FILESYSTEM_DISK=s3 in production to run completely stateless on AWS S3,
    | Cloudflare R2, MinIO, or any S3-compatible object storage. When set to s3,
    | Shopper cPanel media, Spatie MediaLibrary, Filament, Livewire temporary
    | uploads, payment proofs, and return evidence all route to S3 automatically.
    |
    */

    'default' => $defaultDisk,

    /*
    |--------------------------------------------------------------------------
    | Private Customer Document Disk
    |--------------------------------------------------------------------------
    |
    | Disk for sensitive customer uploads (bank transfer proofs and return/RMA
    | evidence). Set AWS_PRIVATE_BUCKET (or PRIVATE_FILESYSTEM_DISK=s3_private)
    | to isolate private documents in a dedicated non-public S3 bucket.
    |
    */

    'private_disk' => $defaultPrivateDisk,

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        // Primary S3 / R2 / MinIO disk (used for public storefront & cPanel media
        // and as the default cloud disk when FILESYSTEM_DISK=s3).
        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'token' => env('AWS_SESSION_TOKEN'),
            'region' => env('AWS_DEFAULT_REGION', 'ap-southeast-3'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'temporary_url' => env('AWS_TEMPORARY_URL'),
            'endpoint' => $s3Endpoint,
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'root' => env('AWS_ROOT', ''),
            'visibility' => env('AWS_VISIBILITY', 'public'),
            // Enable on modern AWS S3 buckets (Object Ownership = Bucket owner enforced /
            // ACLs disabled) and Cloudflare R2 so PutObject & Livewire presigned URLs
            // never fail with AccessControlListNotSupported.
            'disable_acl' => env('AWS_DISABLE_ACL', false),
            // AWS SDK >= 3.337 sends CRC32 checksum headers by default ("when_supported"),
            // which breaks Cloudflare R2, MinIO, and some S3-compatible gateways.
            'request_checksum_calculation' => env('AWS_REQUEST_CHECKSUM_CALCULATION', $s3Endpoint ? 'when_required' : 'when_supported'),
            'response_checksum_validation' => env('AWS_RESPONSE_CHECKSUM_VALIDATION', $s3Endpoint ? 'when_required' : 'when_supported'),
            'throw' => env('AWS_THROW', true),
            'report' => true,
        ],

        // Dedicated private S3 / R2 / MinIO disk for sensitive customer files
        // (payment proofs, return evidence) and ephemeral Livewire temp uploads.
        // Uses AWS_PRIVATE_BUCKET when provided; falls back to AWS_BUCKET with
        // an isolated "private" prefix if sharing one bucket.
        's3_private' => [
            'driver' => 's3',
            'key' => env('AWS_PRIVATE_ACCESS_KEY_ID', env('AWS_ACCESS_KEY_ID')),
            'secret' => env('AWS_PRIVATE_SECRET_ACCESS_KEY', env('AWS_SECRET_ACCESS_KEY')),
            'token' => env('AWS_PRIVATE_SESSION_TOKEN', env('AWS_SESSION_TOKEN')),
            'region' => env('AWS_PRIVATE_DEFAULT_REGION', env('AWS_DEFAULT_REGION', 'ap-southeast-3')),
            'bucket' => $privateBucket ?: env('AWS_BUCKET'),
            'url' => env('AWS_PRIVATE_URL'),
            'temporary_url' => env('AWS_PRIVATE_TEMPORARY_URL', env('AWS_TEMPORARY_URL')),
            'endpoint' => $s3PrivateEndpoint,
            'use_path_style_endpoint' => env('AWS_PRIVATE_USE_PATH_STYLE_ENDPOINT', env('AWS_USE_PATH_STYLE_ENDPOINT', false)),
            'root' => env('AWS_PRIVATE_ROOT', $privateBucket ? '' : 'private'),
            'visibility' => 'private',
            'disable_acl' => env('AWS_PRIVATE_DISABLE_ACL', env('AWS_DISABLE_ACL', false)),
            'request_checksum_calculation' => env('AWS_PRIVATE_REQUEST_CHECKSUM_CALCULATION', env('AWS_REQUEST_CHECKSUM_CALCULATION', $s3PrivateEndpoint ? 'when_required' : 'when_supported')),
            'response_checksum_validation' => env('AWS_PRIVATE_RESPONSE_CHECKSUM_VALIDATION', env('AWS_RESPONSE_CHECKSUM_VALIDATION', $s3PrivateEndpoint ? 'when_required' : 'when_supported')),
            'throw' => env('AWS_THROW', true),
            'report' => true,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Only needed when developing locally with the "public" disk. Not required
    | when running statelessly on S3/R2/MinIO.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
