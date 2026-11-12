<?php

declare(strict_types=1);

return [
    // Oldest Flutter app version (semver) the API still serves; older apps get 426 app.upgrade_required.
    'min_version' => env('MOBILE_MIN_VERSION', '1.0.0'),
];
