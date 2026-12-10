<?php

declare(strict_types=1);

// Platform\Files (ARCHITECTURE 8.1): every school's stored files, private, under schools/{school_id}/.
return [
    // The `files` disk (config/filesystems.php) is the local private disk in development and tests; production sets
    // FILES_DISK to an S3-compatible disk. The disk a file was stored on is kept on its row, so changing this later
    // leaves older files readable.
    'disk' => env('FILES_DISK', 'files'),

    // The website photos' public disk (ARCHITECTURE 8.1, the owner's ruling of 2026-12-10): resized copies of the photos
    // a published website item shows, at permanent, cacheable addresses, written only by Platform\Files\PublicImages.
    // The `website` disk (config/filesystems.php) is a local disk linked at public/website-media in development and
    // tests; production sets WEBSITE_DISK to a public bucket. Never the same disk as `disk`.
    'public_disk' => env('WEBSITE_DISK', 'website'),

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

    // The largest an uploaded workbook's first sheet may be unzipped, and any other part of it (the shared strings,
    // which openspout holds in memory, among them), checked from the zip's own sizes before anything is read
    // (XlsxCells::scan). A 5,000-line bank statement of ten columns is about 5 MB of sheet XML, People's largest
    // import (300 rows of 30 columns) about 1 MB: 64 MB and 32 MB leave ten times that and more, and stay well within
    // a worker's memory.
    'sheet_xml_max_bytes' => 64 * 1024 * 1024,
    'sheet_part_max_bytes' => 32 * 1024 * 1024,

    // The types a document the system made may be (FileStore::putGenerated), beside the upload types: MIME => the
    // extension it is stored with. Kept apart so a person can never upload one (a spreadsheet export, say).
    'generated' => [
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ],
];
