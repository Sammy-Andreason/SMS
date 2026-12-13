<?php

declare(strict_types=1);

use App\Platform\Http\OpenApi\ProblemResponses;
use App\Platform\Http\ProblemCodes;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\Http\FixtureProblemController;

/** The API description as `php artisan api:openapi --path=` writes it, from a temporary file. */
function exportedOpenApi(): string
{
    $path = tempnam(sys_get_temp_dir(), 'openapi-');
    expect($path)->toBeString();
    $path = (string) $path;

    try {
        expect(Artisan::call('api:openapi', ['--path' => $path]))->toBe(0);

        return (string) file_get_contents($path);
    } finally {
        @unlink($path);
    }
}

it('matches the committed API description', function (): void {
    $committed = base_path('../docs/api/openapi-v1.json');

    expect(is_file($committed))->toBeTrue('docs/api/openapi-v1.json is missing: run php artisan api:openapi')
        ->and(exportedOpenApi() === file_get_contents($committed))->toBeTrue('The API changed: run php artisan api:openapi and commit docs/api/openapi-v1.json');
});

it('describes the API with its title, version, server and bearer sign-in, and no docs route', function (): void {
    /** @var array<string, mixed> $spec */
    $spec = json_decode(exportedOpenApi(), true, flags: JSON_THROW_ON_ERROR);

    expect($spec['info'] ?? null)->toMatchArray(['title' => 'School app API', 'version' => 'v1'])
        ->and($spec['servers'] ?? null)->toBe([['url' => '/api']])
        ->and(data_get($spec, 'components.securitySchemes.http'))->toMatchArray(['type' => 'http', 'scheme' => 'bearer'])
        ->and(data_get($spec, 'paths./v1/auth/request-code.post.security'))->toBe([])
        ->and(data_get($spec, 'paths./v1/auth/verify-code.post.responses.422.content.application/problem+json.schema.properties.code.enum'))
        ->toBe([ProblemCodes::VALIDATION_FAILED, ProblemCodes::AUTH_INVALID_CODE])
        ->and(data_get($spec, 'paths./v1/auth/logout.post.responses.401.content.application/problem+json.schema.properties.code.enum'))
        ->toBe([ProblemCodes::AUTH_UNAUTHENTICATED]);

    expect(collect(Route::getRoutes()->getRoutes())->map->uri()->filter(fn (string $uri): bool => str_starts_with($uri, 'docs')))->toBeEmpty();
});

it('documents a Problem an action declares as application/problem+json with its code', function (): void {
    Route::middleware('api')->post('api/v1/fixture/approve', [FixtureProblemController::class, 'approve']);

    /** @var array<string, mixed> $spec */
    $spec = json_decode(exportedOpenApi(), true, flags: JSON_THROW_ON_ERROR);
    $operation = data_get($spec, 'paths./v1/fixture/approve.post');
    expect($operation)->toBeArray()
        ->and(data_get($operation, 'summary'))->toBe('Approve a fixture thing')
        ->and(data_get($operation, 'tags'))->toBe(['Fixture']);

    $conflict = data_get($operation, 'responses.409.content.application/problem+json.schema');
    expect($conflict)->toBeArray()
        ->and(data_get($conflict, 'properties.code.enum'))->toBe([ProblemCodes::REQUEST_IDEMPOTENCY_KEY_REUSED, ProblemCodes::RESOURCE_ID_CONFLICT])
        ->and(data_get($conflict, 'properties.status.enum'))->toBe([409])
        ->and(data_get($conflict, 'required'))->toContain('type', 'title', 'status', 'code', 'detail');
    expect(data_get($operation, 'responses.409.content'))->toHaveKeys(['application/problem+json'])->toHaveCount(1);
    expect(data_get($operation, 'responses.400.content.application/problem+json.schema.properties.code.enum'))->toBe([ProblemCodes::REQUEST_IDEMPOTENCY_KEY_MISSING]);

    // Validation is a problem too, with its errors.
    expect(data_get($operation, 'responses.422.content.application/problem+json.schema.properties.code.enum'))->toBe([ProblemCodes::VALIDATION_FAILED])
        ->and(data_get($operation, 'responses.422.content.application/problem+json.schema.properties'))->toHaveKey('errors');

    // The header the action reads.
    $parameters = data_get($operation, 'parameters');
    $headers = collect(is_array($parameters) ? $parameters : [])->where('in', 'header')->pluck('name')->all();
    expect($headers)->toContain('Idempotency-Key');
});

it('documents the 422 a list answers for a cursor that is not one of its own', function (): void {
    /** @var array<string, mixed> $spec */
    $spec = json_decode(exportedOpenApi(), true, flags: JSON_THROW_ON_ERROR);
    $paths = is_array($spec['paths'] ?? null) ? $spec['paths'] : [];
    $lists = [];

    foreach ($paths as $path => $operations) {
        foreach (is_array($operations) ? $operations : [] as $method => $operation) {
            $parameters = data_get($operation, 'parameters');
            if (collect(is_array($parameters) ? $parameters : [])->contains(fn (mixed $p): bool => data_get($p, 'name') === 'cursor' && data_get($p, 'in') === 'query')) {
                $lists[] = "{$method} {$path}";
                expect(data_get($operation, 'responses.422.content.application/problem+json.schema.properties.code.enum'))->toBe([ProblemCodes::VALIDATION_FAILED], "{$method} {$path}")
                    ->and(data_get($operation, 'responses.422.content.application/problem+json.schema.properties'))->toHaveKey('errors');
            }
        }
    }

    expect($lists)->toContain('get /v1/schools/{school}/inbox', 'get /v1/schools/{school}/children', 'get /v1/schools/{school}/my-sections');
});

it('uses only Scramble attributes outside the OpenApi directory, so a production install without it still boots', function (): void {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));
    $outside = [];

    foreach ($files as $file) {
        $path = $file instanceof SplFileInfo ? $file->getPathname() : '';
        if (! str_ends_with($path, '.php') || str_starts_with($path, app_path('Platform/Http/OpenApi/'))) {
            continue;
        }
        preg_match_all('/^use\s+(Dedoc\\\\[^;\s]+)/m', (string) file_get_contents($path), $matches);
        foreach ($matches[1] as $class) {
            if (! str_starts_with($class, 'Dedoc\\Scramble\\Attributes\\')) {
                $outside[] = "{$path}: {$class}";
            }
        }
    }

    // An attribute is only a name until something asks Reflection for an instance, which only Scramble does.
    expect($outside)->toBe([]);
});

it('refuses to document a Problem code that is not in ProblemCodes', function (): void {
    expect(fn () => ProblemResponses::parse('409 no.such_code'))->toThrow(LogicException::class)
        ->and(fn () => ProblemResponses::parse('conflict'))->toThrow(LogicException::class);
    expect(ProblemResponses::parse('409 resource.id_conflict'))->toBe([409, 'resource.id_conflict']);
});
