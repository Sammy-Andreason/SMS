<?php

declare(strict_types=1);

use App\Modules\School\SchoolServiceProvider;

return [
    'key' => 'school',
    'tier' => 'core',
    'dependsOn' => [],
    'permissions' => [],
    'roleGrants' => [],
    'nav' => [],
    'provider' => SchoolServiceProvider::class,
];
