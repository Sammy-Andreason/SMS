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
    // refused before it is decoded. ImageReencoder lowers it further to what memory_limit leaves room for (about 10
    // bytes a pixel), so the PHP workers that take uploads want memory_limit of 256M or more: a 12-megapixel phone
    // photo needs about 120 MB while it is turned upright and re-encoded.
    'max_image_pixels' => 40_000_000,

    // The types an upload may be, as sniffed from its bytes (never its name or the browser's claim): MIME => the
    // extension it is stored with. Images among them are re-encoded (ImageReencoder).
    'allowed' => [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ],

    // The types an uploaded spreadsheet may be (FileStore::putSheet: a bank statement), as sniffed from its bytes: MIME
    // => the extension it is stored with. Plain CSV text often sniffs as text/plain. Kept apart from `allowed` so a
    // photo field never takes a spreadsheet; the reader that opens one refuses what it cannot read.
    'sheets' => [
        'text/csv' => 'csv',
        'text/plain' => 'csv',
        'application/csv' => 'csv',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ],

    // The types a document the system made may be (FileStore::putGenerated), beside the upload types: MIME => the
    // extension it is stored with. Kept apart so a person can never upload one (a spreadsheet export, say).
    'generated' => [
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ],
];
