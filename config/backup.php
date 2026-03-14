<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Backup Base URL
    |--------------------------------------------------------------------------
    |
    | The base URL where media assets are hosted. Asset paths from the database
    | will be appended to this URL.
    |
    */
    'base_url' => env('BACKUP_BASE_URL', 'https://example.com'),

    /*
    |--------------------------------------------------------------------------
    | Storage Path
    |--------------------------------------------------------------------------
    |
    | Local filesystem path where downloaded media will be stored.
    | Make sure this directory is writable and has sufficient space.
    |
    */
    'storage_path' => env('BACKUP_STORAGE_PATH', storage_path('backups/media')),

    /*
    |--------------------------------------------------------------------------
    | Download Path
    |--------------------------------------------------------------------------
    |
    | Local filesystem path where files downloaded from Google Drive will be saved.
    | This preserves the exact folder structure from Google Drive.
    |
    */
    'download_path' => env('BACKUP_DOWNLOAD_PATH', storage_path('downloads')),

    /*
    |--------------------------------------------------------------------------
    | Batch Size
    |--------------------------------------------------------------------------
    |
    | Number of media items to process in each batch. Adjust based on your
    | server's memory and processing capacity.
    |
    */
    'batch_size' => env('BACKUP_BATCH_SIZE', 100),

    /*
    |--------------------------------------------------------------------------
    | Maximum Download Attempts
    |--------------------------------------------------------------------------
    |
    | Maximum number of retry attempts for failed downloads before marking
    | a media item as permanently failed.
    |
    */
    'max_attempts' => env('BACKUP_MAX_ATTEMPTS', 3),

    /*
    |--------------------------------------------------------------------------
    | HTTP Timeout
    |--------------------------------------------------------------------------
    |
    | Timeout in seconds for HTTP requests when downloading media.
    |
    */
    'timeout' => env('BACKUP_TIMEOUT', 60),

    /*
    |--------------------------------------------------------------------------
    | Retry Delay
    |--------------------------------------------------------------------------
    |
    | Delay in milliseconds between retry attempts.
    |
    */
    'retry_delay' => env('BACKUP_RETRY_DELAY', 1000),

    /*
    |--------------------------------------------------------------------------
    | Collection Fields
    |--------------------------------------------------------------------------
    |
    | Fields in the collections table that contain media URLs.
    |
    */
    'collection_fields' => [
        'cover_sticker',
        'cover_sticker_thumb',
        'url',
    ],

    /*
    |--------------------------------------------------------------------------
    | Sticker Fields
    |--------------------------------------------------------------------------
    |
    | Fields in the stickers table that contain media URLs.
    |
    */
    'sticker_fields' => [
        'url',
        'thumb_url',
        'gif_url',
        'webp_url',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mirror Server Structure
    |--------------------------------------------------------------------------
    |
    | When true, preserves the exact folder structure from the server URLs.
    | When false, uses custom sharding/organization.
    |
    */
    'mirror_structure' => env('BACKUP_MIRROR_STRUCTURE', true),

    /*
    |--------------------------------------------------------------------------
    | Folder Sharding (only if mirror_structure is false)
    |--------------------------------------------------------------------------
    |
    | Enable folder sharding to distribute files across multiple directories.
    | Useful for filesystems with limitations on files per directory.
    |
    */
    'enable_sharding' => env('BACKUP_ENABLE_SHARDING', false),

    /*
    |--------------------------------------------------------------------------
    | Sharding Depth (only if mirror_structure is false)
    |--------------------------------------------------------------------------
    |
    | Number of characters to use for folder sharding (e.g., 2 = ab/cd/file.jpg)
    |
    */
    'sharding_depth' => env('BACKUP_SHARDING_DEPTH', 2),

    /*
    |--------------------------------------------------------------------------
    | Concurrent Downloads
    |--------------------------------------------------------------------------
    |
    | Whether to allow concurrent downloads from multiple workers.
    | Uses advisory locking to prevent conflicts.
    |
    */
    'allow_concurrent' => env('BACKUP_ALLOW_CONCURRENT', true),
];
