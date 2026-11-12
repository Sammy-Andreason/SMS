<?php

declare(strict_types=1);

use Tests\Fixtures\Modules\Bad\BadServiceProvider;

// Declares no dependency, yet BadServiceProvider imports Good\Models\Thing.
return [
    'key' => 'bad',
    'tier' => 'feature',
    'dependsOn' => [],
    'permissions' => [],
    'roleGrants' => [],
    'nav' => [],
    'provider' => BadServiceProvider::class,
];
