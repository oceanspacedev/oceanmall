<?php

$defaultDisk = env('FILESYSTEM_DISK', 'local');
$filamentDisk = env('FILAMENT_FILESYSTEM_DISK')
    ?: env('SHOPPER_MEDIA_DISK')
    ?: env('MEDIA_DISK')
    ?: ($defaultDisk === 'local' ? 'public' : $defaultDisk);

return [

    'broadcasting' => [],

    // Align Filament's default upload disk with Shopper media & S3 so every
    // cPanel FileUpload / SpatieMediaLibraryFileUpload writes directly to S3
    // when FILESYSTEM_DISK=s3 without touching local storage.
    'default_filesystem_disk' => $filamentDisk,

    'temporary_file_url_expiry_minutes' => 30,

    'assets_path' => null,

    'cache_store' => null,

    'cache_path' => base_path('bootstrap/cache/filament'),

    'livewire_loading_delay' => 'default',

    'file_generation' => [
        'flags' => [],
    ],

    'system_route_prefix' => 'filament',

];
