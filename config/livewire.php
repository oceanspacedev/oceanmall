<?php

$defaultDisk = env('FILESYSTEM_DISK', 'local');
$privateBucket = env('AWS_PRIVATE_BUCKET');
$tempUploadDisk = env('LIVEWIRE_TEMP_UPLOAD_DISK')
    ?: ($privateBucket ? 's3_private' : $defaultDisk);

return [

    'class_namespace' => 'App\\Livewire',

    'view_path' => resource_path('views/livewire'),

    'layout' => 'components.layouts.app',

    'lazy_placeholder' => null,

    /*
    |---------------------------------------------------------------------------
    | Temporary File Uploads (Stateless Multi-Node Ready)
    |---------------------------------------------------------------------------
    |
    | When FILESYSTEM_DISK=s3 (or AWS_PRIVATE_BUCKET / LIVEWIRE_TEMP_UPLOAD_DISK
    | is configured), Livewire uploads temporary cPanel files directly to S3
    | via pre-signed URLs so load-balanced app nodes need zero sticky sessions
    | and zero shared local disks. Configure a 24h S3 lifecycle expiration rule
    | on the "livewire-tmp/" prefix.
    |
    */

    'temporary_file_upload' => [
        'disk' => $tempUploadDisk,
        'rules' => null,
        'directory' => env('LIVEWIRE_TEMP_UPLOAD_DIRECTORY', 'livewire-tmp'),
        'middleware' => null,
        'preview_mimes' => [
            'png', 'gif', 'bmp', 'svg', 'wav', 'mp4',
            'mov', 'avi', 'wmv', 'mp3', 'm4a',
            'jpg', 'jpeg', 'mpga', 'webp', 'wma',
        ],
        'max_upload_time' => 5,
        'cleanup' => true,
    ],

    'render_on_redirect' => false,

    'legacy_model_binding' => false,

    'inject_assets' => true,

    'navigate' => [
        'show_progress_bar' => true,
        'progress_bar_color' => '#2299dd',
    ],

    'inject_morph_markers' => true,

    'smart_wire_keys' => false,

    'pagination_theme' => 'tailwind',

    'release_token' => 'a',
];
