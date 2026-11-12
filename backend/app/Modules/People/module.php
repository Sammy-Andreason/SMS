<?php

declare(strict_types=1);

use App\Modules\People\PeopleServiceProvider;

return [
    'key' => 'people',
    'tier' => 'core',
    'dependsOn' => ['school'],
    'permissions' => [],
    'roleGrants' => [],
    'nav' => [],
    'provider' => PeopleServiceProvider::class,
];
