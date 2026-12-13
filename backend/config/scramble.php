<?php

use App\Platform\Http\OpenApi\ProblemExceptions;
use App\Platform\Http\OpenApi\ProblemResponses;

// Scramble (dev only) writes the API description: `php artisan api:openapi` (OpenApiServiceProvider). No docs route
// is served in any environment (expose(false)). This file names no Scramble class constant, so it loads where the
// package is not installed (production); openapi_version keeps Scramble's default, 3.1.0.
return [
    'api_path' => 'api',

    'api_domain' => null,

    'export_path' => '../docs/api/openapi-v1.json',

    'info' => [
        'version' => 'v1',
        'description' => 'The school app API. Errors are application/problem+json with a stable `code`.',
    ],

    'ui' => [
        'title' => 'School app API',
    ],

    // Replaced by a literal /api in OpenApiServiceProvider, so the file never carries a host.
    'servers' => null,

    'enum_cases_description_strategy' => 'description',

    'enum_cases_names_strategy' => false,

    'enum_cases_auto_description_strategy' => false,

    'flatten_deep_query_parameters' => true,

    'middleware' => [],

    // In config, not Scramble::registerExtensions(): Scramble reads its operation extensions while it boots, before
    // this app's providers. Class names only, so the file still loads without the package.
    'extensions' => [
        ProblemResponses::class,
        ProblemExceptions::class,
    ],

    // Set in OpenApiServiceProvider (bearer for routes behind `auth:*`).
    'security_strategy' => null,
];
