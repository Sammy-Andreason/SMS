<?php

declare(strict_types=1);

use Tests\Fixtures\Modules\Good\GoodServiceProvider;

return [
    'key' => 'good',
    'tier' => 'feature',
    'dependsOn' => [],
    'permissions' => [],
    'roleGrants' => [],
    'nav' => [],
    'provider' => GoodServiceProvider::class,
];
