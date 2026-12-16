<?php

declare(strict_types=1);

use App\Platform\Http\ProblemCodes;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

// The committed API description read whole (plan task C2): every API route is in it with its sign-in and permission
// refusals, its idempotency key and its validation problem, a JSON object for each success, and no contact field.
// OpenApiSpecTest keeps the file equal to what the code generates, so these hold for the code too.

/** @return array<string, mixed> */
function committedOpenApi(): array
{
    /** @var array<string, mixed> $spec */
    $spec = json_decode((string) file_get_contents(base_path('../docs/api/openapi-v1.json')), true, flags: JSON_THROW_ON_ERROR);

    return $spec;
}

/**
 * Every operation of the description, keyed "<method> <path>" (decoded JSON, so its keys are not typed).
 *
 * @return array<string, array<mixed>>
 */
function openApiOperations(): array
{
    $operations = [];
    $paths = committedOpenApi()['paths'] ?? [];

    foreach (is_array($paths) ? $paths : [] as $path => $methods) {
        foreach (is_array($methods) ? $methods : [] as $method => $operation) {
            if (is_array($operation) && in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true)) {
                $operations["{$method} {$path}"] = $operation;
            }
        }
    }

    return $operations;
}

/**
 * The one API route kept out of the description, by name: the signed file link the app opens (plan F2, P49), which
 * answers a file, not JSON, and takes no token. Only this name is skipped, so any other undescribed route still fails.
 */
const UNDESCRIBED_API_ROUTE = 'platform.files.app';

/**
 * The API's routes, keyed as the description's operations ("post /v1/..."), but for UNDESCRIBED_API_ROUTE.
 *
 * @return array<string, RoutingRoute>
 */
function apiRoutes(): array
{
    $routes = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/') || $route->getName() === UNDESCRIBED_API_ROUTE) {
            continue;
        }
        foreach ($route->methods() as $method) {
            if ($method !== 'HEAD') {
                $routes[strtolower($method).' '.substr($route->uri(), 3)] = $route;
            }
        }
    }

    return $routes;
}

/**
 * The problem codes an operation documents for a status.
 *
 * @param  array<mixed>  $operation
 * @return list<string>
 */
function documentedCodes(array $operation, int $status): array
{
    $codes = data_get($operation, "responses.{$status}.content.application/problem+json.schema.properties.code.enum");

    return is_array($codes) ? array_values(array_filter($codes, is_string(...))) : [];
}

/**
 * A schema with its `$ref` followed into the components.
 *
 * @param  array<mixed>  $schema
 * @return array<mixed>
 */
function resolvedSchema(array $schema): array
{
    $ref = $schema['$ref'] ?? null;
    if (! is_string($ref)) {
        return $schema;
    }

    $target = data_get(committedOpenApi(), str_replace('/', '.', substr($ref, 2)));

    return is_array($target) ? resolvedSchema($target) : [];
}

/**
 * Every property name anywhere in a part of the description.
 *
 * @return list<string>
 */
function propertyNames(mixed $node): array
{
    if (! is_array($node)) {
        return [];
    }

    $names = [];
    if (is_array($node['properties'] ?? null)) {
        $names = array_map(strval(...), array_keys($node['properties']));
    }
    foreach ($node as $child) {
        $names = [...$names, ...propertyNames($child)];
    }

    return $names;
}

it('describes every API route, and only API routes', function (): void {
    $routes = array_keys(apiRoutes());
    $operations = array_keys(openApiOperations());
    sort($routes);
    sort($operations);

    expect($operations)->toBe($routes)
        ->and($operations)->toContain('post /v1/schools/{school}/attendance/sync', 'post /v1/schools/{school}/discipline/notes');
});

it('documents the sign-in and permission refusals on every school route', function (): void {
    $school = array_filter(openApiOperations(), fn (string $key): bool => str_contains($key, ' /v1/schools/{school}/'), ARRAY_FILTER_USE_KEY);
    expect($school)->toHaveKey('get /v1/schools/{school}/attendance/sync');

    foreach ($school as $key => $operation) {
        expect(in_array(ProblemCodes::AUTH_UNAUTHENTICATED, documentedCodes($operation, 401), true))->toBeTrue($key)
            ->and(in_array(ProblemCodes::SCHOOL_FORBIDDEN, documentedCodes($operation, 403), true))->toBeTrue($key);
    }
});

it('documents the Idempotency-Key header and its two problems on every route behind idempotent', function (): void {
    $operations = openApiOperations();
    $idempotent = array_keys(array_filter(apiRoutes(), fn (RoutingRoute $route): bool => in_array('idempotent', $route->gatherMiddleware(), true)));
    expect($idempotent)->toContain('post /v1/schools/{school}/attendance/leave-requests/{leaveRequest}/accept', 'post /v1/schools/{school}/discipline/notes/{note}/withdraw');

    foreach ($idempotent as $key) {
        $operation = $operations[$key] ?? [];
        $header = collect(is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [])
            ->first(fn (mixed $p): bool => data_get($p, 'in') === 'header' && data_get($p, 'name') === 'Idempotency-Key');

        expect(data_get($header, 'required'))->toBeTrue($key)
            ->and(in_array(ProblemCodes::REQUEST_IDEMPOTENCY_KEY_MISSING, documentedCodes($operation, 400), true))->toBeTrue($key)
            ->and(in_array(ProblemCodes::REQUEST_IDEMPOTENCY_KEY_REUSED, documentedCodes($operation, 409), true))->toBeTrue($key);
    }
});

it('documents the validation problem on every action that takes a body', function (): void {
    $withBody = array_filter(openApiOperations(), fn (array $operation): bool => isset($operation['requestBody']));
    expect($withBody)->toHaveKey('post /v1/schools/{school}/attendance/leave-requests/{leaveRequest}/accept');

    foreach ($withBody as $key => $operation) {
        expect(in_array(ProblemCodes::VALIDATION_FAILED, documentedCodes($operation, 422), true))->toBeTrue($key);
    }
});

it('answers a JSON object on every success with a body', function (): void {
    foreach (openApiOperations() as $key => $operation) {
        foreach (is_array($operation['responses'] ?? null) ? $operation['responses'] : [] as $status => $response) {
            $schema = data_get($response, 'content.application/json.schema');
            if ((int) $status >= 300 || ! is_array($schema)) {
                continue;
            }

            expect(resolvedSchema($schema)['type'] ?? null)->toBe('object', "{$key} {$status}");
        }
    }
});

it('names no contact or identity field anywhere', function (): void {
    $contact = array_filter(array_unique(propertyNames(committedOpenApi())), fn (string $name): bool => preg_match('/phone|email|mobile|(^|_)cid($|_)|address/i', $name) === 1);

    expect(array_values($contact))->toBe([]);
});

it('keeps a problem\'s own member that the action declares, as an optional field', function (): void {
    // The claim POST's 409 carries first_used_on with fees.duplicate_journal_number, never with resource.id_conflict
    // (Phase F review minor 5): a client generated from the file has the field to read the date from.
    $conflict = data_get(openApiOperations()['post /v1/schools/{school}/children/{student}/fees/claims'], 'responses.409.content.application/problem+json.schema');

    expect(data_get($conflict, 'properties.first_used_on.type'))->toBe('string')
        ->and(data_get($conflict, 'properties.code.enum'))->toBe(['fees.duplicate_journal_number', 'resource.id_conflict'])
        ->and(data_get($conflict, 'required'))->toBe(['type', 'title', 'status', 'code', 'detail']);
});
