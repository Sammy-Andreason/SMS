<?php

declare(strict_types=1);

use App\Platform\Http\Idempotency\IdempotencyKey;
use App\Platform\Http\Idempotency\Idempotent;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
 * The `idempotent` middleware called directly (IdempotencyTest drives it through a real route): what it stores for a
 * request, how it treats an expired key, and the answers a route seldom gives (a 499, a streamed body).
 */

/**
 * A POST to /fixture/hash/7 with $key, by $user, its JSON body $json, on a route named $name (unnamed when null; no
 * route at all when $withRoute is false).
 */
function idemRequest(?User $user, string $key, string $json = '{"name":"Stamp"}', ?string $name = 'fixture.hash', bool $withRoute = true): Request
{
    $request = Request::create('/fixture/hash/7', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => $key], $json);
    $request->setUserResolver(fn (): ?User => $user);

    if ($withRoute) {
        $route = new Route('POST', 'fixture/hash/{id}', fn (): null => null);
        if ($name !== null) {
            $route->name($name);
        }
        $request->setRouteResolver(fn (): Route => $route);
    }

    return $request;
}

/**
 * Runs the middleware in $school for $request; $next answers $answer and counts its calls in $calls.
 */
function idemRun(School $school, Request $request, Response $answer, int &$calls = 0, ?Closure $during = null): Response
{
    return inSchool($school, function () use ($request, $answer, &$calls, $during): Response {
        return app(Idempotent::class)->handle($request, function () use ($answer, &$calls, $during): Response {
            $calls++;
            if ($during !== null) {
                $during();
            }

            return $answer;
        });
    });
}

function idemRow(School $school, string $key): ?IdempotencyKey
{
    return inSchool($school, fn (): ?IdempotencyKey => IdempotencyKey::query()->where('key', $key)->first());
}

/** sha256 of the lines the middleware hashes: method, route name, path and canonical JSON body. */
function idemHash(string $name, string $canonicalBody): string
{
    return hash('sha256', "POST\n{$name}\nfixture/hash/7\n{$canonicalBody}");
}

it('runs only for a signed-in user inside a school', function (): void {
    [$a] = twoSchools();
    $user = User::factory()->create();
    $next = fn (): Response => new Response('ran');

    expect(fn () => inSchool($a, fn () => app(Idempotent::class)->handle(idemRequest(null, 'k1'), $next)))
        ->toThrow(LogicException::class, 'The idempotent middleware runs only on signed-in routes inside the school group.')
        ->and(fn () => app(Idempotent::class)->handle(idemRequest($user, 'k2'), $next))
        ->toThrow(LogicException::class, 'The idempotent middleware runs only on signed-in routes inside the school group.')
        ->and(inSchool($a, fn (): int => IdempotencyKey::query()->count()))->toBe(0);
});

it('hashes the method, the route name, the path and the body with its keys sorted at every depth', function (): void {
    [$a] = twoSchools();
    $user = User::factory()->create();

    // Keys sorted in every object, lists kept in order, slashes and non-ASCII letters written as they are.
    idemRun($a, idemRequest($user, 'named', '{"b":{"z":1,"a":"café/x"},"a":[2,1]}'), new Response('{}', 201));
    expect(idemRow($a, 'named')?->request_hash)->toBe(idemHash('fixture.hash', '{"a":[2,1],"b":{"a":"café/x","z":1}}'));

    // An unnamed route is known by its URI; a request with no route by nothing.
    idemRun($a, idemRequest($user, 'unnamed', '{}', null), new Response('{}', 201));
    expect(idemRow($a, 'unnamed')?->request_hash)->toBe(idemHash('fixture/hash/{id}', '[]'));

    idemRun($a, idemRequest($user, 'routeless', '{}', withRoute: false), new Response('{}', 201));
    expect(idemRow($a, 'routeless')?->request_hash)->toBe(idemHash('', '[]'));
});

it('writes the key row with its times before the work runs', function (): void {
    [$a] = twoSchools();
    $user = User::factory()->create();
    Carbon::setTestNow('2027-03-01 08:00:00');

    $seen = null;
    idemRun($a, idemRequest($user, 'timed'), new Response('{}', 201), during: function () use (&$seen): void {
        $seen = IdempotencyKey::query()->where('key', 'timed')->first();
    });

    expect($seen?->created_at?->toDateTimeString())->toBe('2027-03-01 08:00:00')
        ->and($seen?->updated_at?->toDateTimeString())->toBe('2027-03-01 08:00:00')
        ->and($seen?->expires_at->toDateTimeString())->toBe('2027-03-02 08:00:00')
        ->and($seen?->response_status)->toBeNull();
});

it('stores a 499 as a final answer and rolls a 500 back', function (): void {
    [$a] = twoSchools();
    $user = User::factory()->create();

    idemRun($a, idemRequest($user, 'client-closed'), new Response('gone', 499));
    expect(idemRow($a, 'client-closed')?->response_status)->toBe(499);

    expect(idemRun($a, idemRequest($user, 'broken'), new Response('oops', 500))->getStatusCode())->toBe(500)
        ->and(idemRow($a, 'broken'))->toBeNull();
});

it('stores an empty body and no content type for a streamed answer, and replays it so', function (): void {
    [$a] = twoSchools();
    $user = User::factory()->create();
    $streamed = new StreamedResponse(fn (): null => null, 202);
    $streamed->headers->remove('Content-Type');

    idemRun($a, idemRequest($user, 'streamed'), $streamed);
    $row = idemRow($a, 'streamed');
    expect($row?->response_body)->toBe('')
        ->and($row?->response_content_type)->toBeNull();

    $calls = 0;
    $replay = idemRun($a, idemRequest($user, 'streamed'), new Response('again', 201), $calls);
    expect($calls)->toBe(0)
        ->and($replay->getStatusCode())->toBe(202)
        ->and($replay->getContent())->toBe('')
        ->and($replay->headers->has('Content-Type'))->toBeFalse()
        ->and($replay->headers->get(Idempotent::REPLAY_HEADER))->toBe('true');
});

it('runs an expired key again as a new first request, with the new request\'s hash', function (): void {
    [$a] = twoSchools();
    $user = User::factory()->create();
    $hash = idemHash('fixture.hash', '{"name":"Stamp"}');
    Carbon::setTestNow('2027-03-01 08:00:00');

    // Expired, once for this very request and once for another body.
    foreach (['same' => $hash, 'other' => hash('sha256', 'another body')] as $key => $stored) {
        inSchool($a, fn () => IdempotencyKey::factory()->create([
            'user_id' => $user->id, 'key' => $key, 'request_hash' => $stored, 'response_status' => 409,
            'response_body' => 'old', 'expires_at' => now()->subMinute(),
        ]));

        $calls = 0;
        $answer = idemRun($a, idemRequest($user, $key), new Response('new', 201, ['Content-Type' => 'text/plain']), $calls);
        $row = idemRow($a, $key);

        expect($calls)->toBe(1)
            ->and($answer->headers->has(Idempotent::REPLAY_HEADER))->toBeFalse()
            ->and($row?->request_hash)->toBe($hash)
            ->and($row?->response_status)->toBe(201)
            ->and($row?->response_body)->toBe('new')
            ->and($row?->expires_at->toDateTimeString())->toBe('2027-03-02 08:00:00');
    }
});

it('takes the request\'s hash over a key row with no answer yet', function (): void {
    [$a] = twoSchools();
    $user = User::factory()->create();
    inSchool($a, fn () => IdempotencyKey::factory()->create([
        'user_id' => $user->id, 'key' => 'unanswered', 'request_hash' => hash('sha256', 'another body'),
        'response_status' => null, 'response_body' => null, 'response_content_type' => null,
    ]));

    $calls = 0;
    idemRun($a, idemRequest($user, 'unanswered'), new Response('{}', 201), $calls);

    expect($calls)->toBe(1)
        ->and(idemRow($a, 'unanswered')?->request_hash)->toBe(idemHash('fixture.hash', '{"name":"Stamp"}'));
});
