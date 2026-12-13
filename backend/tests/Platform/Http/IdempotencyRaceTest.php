<?php

declare(strict_types=1);

use App\Platform\Http\Idempotency\IdempotencyKey;
use App\Platform\Http\Idempotency\Idempotent;
use App\Platform\Http\Problem;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

/** A POST with $key as its Idempotency-Key, signed in as $user. */
function racedRequest(User $user, string $key, string $name): Request
{
    $request = Request::create('/api/v1/schools/raced/fixture/stamp', 'POST', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => $key], content: (string) json_encode(['name' => $name]));
    $request->setUserResolver(fn (): User => $user);

    return $request;
}

/** The hash Idempotent stores for $request (private there; the holder must store the same one). */
function racedHash(Request $request): string
{
    $hash = (new ReflectionMethod(Idempotent::class, 'hash'))->invoke(null, $request);

    return is_string($hash) ? $hash : throw new LogicException('No hash.');
}

/*
 * Two first requests with one key at once (A5-m2), on two real connections outside the test's wrapping transaction.
 * The other process is the first request: it has inserted the key row and stored its answer, and has not committed.
 * This request's insert must wait for that commit, then answer with the stored response (or 409 for another body),
 * and never run the work a second time.
 */
it('makes the second of two simultaneous first requests with one key wait, then replay the first', function (string $otherName, int $status): void {
    $school = null;
    $user = null;
    $holder = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        $user = User::factory()->create();
        app(CurrentSchool::class)->set($school);
        $key = (string) Str::uuid7();
        $theirs = racedRequest($user, $key, $otherName);

        $holder = RaceHolder::start('idempotency_race_holder', <<<'PHP'
            $pdo->prepare("insert into idempotency_keys (id, school_id, user_id, key, request_hash, response_status, response_body, response_content_type, expires_at, created_at, updated_at)
                values (?, ?, ?, ?, ?, 201, '{\"data\":{\"id\":\"first\"}}', 'application/json', now() + interval '1 day', now(), now())")
                ->execute([$c['id'], $c['school'], $c['user'], $c['key'], $c['hash']]);
            PHP, ['id' => (string) Str::uuid7(), 'school' => $school->id, 'user' => $user->id, 'key' => $key, 'hash' => racedHash($theirs)]);

        $ran = false;
        $started = microtime(true);
        try {
            $response = app(Idempotent::class)->handle(racedRequest($user, $key, 'Mine'), function () use (&$ran): Response {
                $ran = true;

                return new Response('{"data":{"id":"second"}}', 201);
            });
        } catch (Problem $problem) {
            $response = $problem->toResponse();
        }
        $waited = microtime(true) - $started;
        $holder->output();

        expect($ran)->toBeFalse()
            ->and($waited)->toBeGreaterThan(0.3) // it waited for the first request's commit
            ->and($response->getStatusCode())->toBe($status)
            ->and(IdempotencyKey::query()->count())->toBe(1);

        if ($status === 201) {
            expect($response->getContent())->toBe('{"data":{"id":"first"}}')
                ->and($response->headers->get(Idempotent::REPLAY_HEADER))->toBe('true');
        }
    } finally {
        $holder?->close();
        RaceConnection::close($school, function () use ($user): void {
            IdempotencyKey::query()->get()->each(fn (IdempotencyKey $row) => $row->delete());
            $user?->delete();
        });
    }
})->with([
    'the same body: the first answer is replayed' => ['Mine', 201],
    'another body: the key is reused, 409' => ['Theirs', 409],
]);
