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
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        // Source bucket for uploaded videos. Written by the app; read-only by the
        // external s3-hls transcoder, which renders HLS into the "hls" disk below.
        's3' => [
            'driver' => 's3',
            // Laravel defaults this off: readStream would otherwise buffer the
            // whole SDK GetObject response before yielding a resource.
            'stream_reads' => true,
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

        // Uploaded photos live in their own bucket so the video transcoder never
        // scans them. Falls back to the AWS_* R2 account/endpoint when PHOTOS_*
        // values are not set, so a single R2 account can host all buckets.
        // Note: `?:` (not env() defaults) so that a blank PHOTOS_* value — which
        // dotenv treats as set ('') — still falls back to the AWS_* credentials
        // rather than producing empty config.
        'photos' => [
            'driver' => 's3',
            'stream_reads' => true,
            'key' => env('PHOTOS_ACCESS_KEY_ID') ?: env('AWS_ACCESS_KEY_ID'),
            'secret' => env('PHOTOS_SECRET_ACCESS_KEY') ?: env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('PHOTOS_REGION') ?: env('AWS_DEFAULT_REGION'),
            'bucket' => env('PHOTOS_BUCKET'),
            'endpoint' => env('PHOTOS_ENDPOINT') ?: env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => filter_var(env('PHOTOS_USE_PATH_STYLE_ENDPOINT') ?: env('AWS_USE_PATH_STYLE_ENDPOINT', false), FILTER_VALIDATE_BOOLEAN),
            'throw' => false,
            'report' => false,
        ],

        // HLS output bucket written by the s3-hls transcoder. The app reads
        // mapping objects (mappings/<source-key>.json) from here to resolve a
        // playable master playlist. Permanent cleanup deletes private mappings
        // and output trees only after their final media reference is released.
        'hls' => [
            'driver' => 's3',
            'stream_reads' => true,
            'key' => env('HLS_ACCESS_KEY_ID') ?: env('AWS_ACCESS_KEY_ID'),
            'secret' => env('HLS_SECRET_ACCESS_KEY') ?: env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('HLS_REGION') ?: env('AWS_DEFAULT_REGION'),
            'bucket' => env('HLS_BUCKET'),
            'endpoint' => env('HLS_ENDPOINT') ?: env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => filter_var(env('HLS_USE_PATH_STYLE_ENDPOINT') ?: env('AWS_USE_PATH_STYLE_ENDPOINT', false), FILTER_VALIDATE_BOOLEAN),
            'throw' => false,
            'report' => false,
        ],

        // Second copy of the uploads (docs/media/backup.md): a private bucket
        // for this site alone, preferably with another provider. Deliberately
        // no fallback to the AWS_* values, and the key needs no delete right.
        'media_backup' => [
            'driver' => 's3',
            'stream_reads' => true,
            'key' => env('MEDIA_BACKUP_ACCESS_KEY_ID'),
            'secret' => env('MEDIA_BACKUP_SECRET_ACCESS_KEY'),
            'region' => env('MEDIA_BACKUP_REGION'),
            'bucket' => env('MEDIA_BACKUP_BUCKET'),
            'endpoint' => env('MEDIA_BACKUP_ENDPOINT'),
            'use_path_style_endpoint' => env('MEDIA_BACKUP_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => true,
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
