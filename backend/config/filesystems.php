<?php

return [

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

        // PRIVATE_FILES_ROOT moves this disk and `files` elsewhere: the pilot dry run's own folder (.env.dryrun.example).
        'local' => [
            'driver' => 'local',
            'root' => env('PRIVATE_FILES_ROOT', storage_path('app/private')),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        // Platform\Files in development and tests (config/files.php). Private: nothing here is served directly;
        // a file is downloaded only through the signed platform.files.download route.
        'files' => [
            'driver' => 'local',
            'root' => env('PRIVATE_FILES_ROOT', storage_path('app/private')),
            'throw' => true,
            'report' => false,
        ],

        // The website photos' public copies (config files.public_disk; only Platform\Files\PublicImages uses it), served
        // as static files through the public/website-media link. Production uses a public bucket instead (WEBSITE_DISK).
        'website' => [
            'driver' => 'local',
            'root' => storage_path('app/website'),
            'visibility' => 'public',
            'throw' => true,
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
        public_path('website-media') => storage_path('app/website'),
    ],

];
