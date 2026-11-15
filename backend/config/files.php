<?php

declare(strict_types=1);

// Platform\Files (ARCHITECTURE 8.1): every school's stored files, private, under schools/{school_id}/.
return [
    // The `files` disk (config/filesystems.php) is the local private disk in development and tests; production sets
    // FILES_DISK to an S3-compatible disk. The disk a file was stored on is kept on its row, so changing this later
    // leaves older files readable.
    'disk' => env('FILES_DISK', 'files'),

    // The largest upload accepted, in bytes. At most Livewire's own temporary-upload limit (12 MB), which refuses
    // anything bigger before it reaches FileStore.
    'max_upload_bytes' => (int) env('FILES_MAX_UPLOAD_BYTES', 10 * 1024 * 1024),

    // The largest image accepted, in pixels (width x height), so a small file that decodes into a huge bitmap is
    // refused before it is decoded.
    'max_image_pixels' => 40_000_000,

    // The types an upload may be, as sniffed from its bytes (never its name or the browser's claim): MIME => the
    // extension it is stored with. Images among them are re-encoded (ImageReencoder).
    'allowed' => [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ],
];
