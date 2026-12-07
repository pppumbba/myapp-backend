<?php

$config = [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            // What CustomerSchema puts each customer's own folder under (the root itself is the first customer's).
            'customer_base' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        // Profile pictures: users are shared by all customers, so this root never moves with one.
        'avatars' => [
            'driver' => 'local',
            'root' => storage_path('app/avatars'),
            'throw' => false,
            'report' => false,
        ],

        // Apps' own pictures (AppImageController).
        'app-images' => [
            'driver' => 'local',
            'root' => storage_path('app/app-images'),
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

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];

/*
 * Cloudflare R2 (S3-compatible), when R2_BUCKET is set: the private disks become folders of one bucket, so
 * uploads, PDFs and pictures outlive a server without a disk of its own (Render Free). public stays local.
 */
if (env('R2_BUCKET')) {
    $r2 = fn (string $folder) => [
        'driver' => 's3',
        'key' => env('R2_ACCESS_KEY_ID'),
        'secret' => env('R2_SECRET_ACCESS_KEY'),
        'region' => 'auto',
        'bucket' => env('R2_BUCKET'),
        // The account's address only: Cloudflare also shows it with /<bucket> on the end, which would double the bucket.
        'endpoint' => preg_replace('#^(https?://[^/]+).*$#', '$1', (string) env('R2_ENDPOINT')),
        'use_path_style_endpoint' => true,
        'root' => $folder,
        'throw' => false,
        'report' => false,
    ];
    $config['disks']['local'] = $r2('private') + ['customer_base' => 'private'];
    $config['disks']['avatars'] = $r2('avatars');
    $config['disks']['app-images'] = $r2('app-images');
}

return $config;
