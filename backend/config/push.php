<?php

declare(strict_types=1);

return [
    // `fcm` sends through Firebase Cloud Messaging (HTTP v1); `log` writes the type, school and record ids to the log
    // (the development default); `fake` is the test suite's recorder (phpunit.xml).
    'driver' => env('PUSH_DRIVER', 'log'),

    'fcm' => [
        'project_id' => env('FCM_PROJECT_ID', ''),
        // The service account's JSON, or the path of its JSON file. Never committed.
        'credentials' => env('FCM_CREDENTIALS', ''),
    ],
];
